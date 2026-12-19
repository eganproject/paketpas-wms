<?php

namespace App\Http\Controllers\Admin;

use App\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ProductGroupRequest;
use App\Models\Product;
use App\Models\ProductGroup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Produk induk dan varian-variannya.
 *
 * Varian adalah baris products biasa, jadi yang dikerjakan di sini hanya
 * mengelompokkan: membuat induk beserta SKU variannya sekaligus, menambah
 * atau melepas varian, dan menjaga nama varian tetap mengikuti induknya.
 * Stok tidak pernah disentuh.
 */
class ProductGroupController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:products.view', only: ['show']),
            new Middleware('can:products.create', only: ['store', 'addVariants']),
            new Middleware('can:products.update', only: ['edit', 'update', 'attach', 'detach']),
            new Middleware('can:products.delete', only: ['destroy']),
        ];
    }

    public function store(ProductGroupRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $group = DB::transaction(function () use ($request, $data) {
            $group = ProductGroup::create($this->groupAttributes($data));
            $this->storeImage($group, $request->file('image'));
            $this->saveOptions($group, $request, $data);

            foreach ($data['variants'] as $row) {
                $this->createVariant($group, $row);
            }

            return $group;
        });

        return redirect()
            ->route('admin.products.groups.show', $group)
            ->with('success', "Produk {$group->name} dibuat dengan ".count($data['variants']).' varian.');
    }

    public function show(ProductGroup $productGroup): View
    {
        $productGroup->load('variants');
        $productGroup->variants->each->setRelation('group', $productGroup);

        // Untuk JSON: induk di dalam tiap varian tanpa daftar variannya
        // lagi, supaya tidak berulang tanpa akhir saat diserialisasi.
        // Gambar varian tetap bisa jatuh ke gambar induknya.
        $bare = (clone $productGroup)->setRelations([]);
        $productGroup->variants->each->setRelation('group', $bare);

        return view('admin.products.groups.show', [
            'group' => $productGroup,
            'options' => $this->optionsPayload($productGroup),
            'committed' => Product::committedUnits($productGroup->variants->pluck('id')),
            // Barang tanpa induk yang bisa dijadikan varian produk ini.
            'candidates' => Product::singles()
                ->whereNull('product_group_id')
                ->orderBy('name')
                ->get(['id', 'sku', 'name']),
        ]);
    }

    public function edit(ProductGroup $productGroup): View
    {
        $productGroup->load('variants');
        $canCost = (bool) auth()->user()?->can('fields.cost');

        return view('admin.products.groups.edit', [
            'group' => (clone $productGroup)->setRelations([]),
            'options' => $this->optionsPayload($productGroup),
            'location_codes' => \App\Models\WarehouseLocation::codeSuggestions(),
            // Semua varian, termasuk yang nonaktif, supaya opsi yang ditambah
            // lagi memakai SKU lamanya alih-alih membuat SKU kembar.
            'variants' => $productGroup->variants->map(fn (Product $variant) => [
                'id' => $variant->id,
                'option1' => $variant->option1,
                'option2' => $variant->option2,
                'sku' => $variant->sku,
                'barcode' => $variant->barcode,
                'location' => $variant->location,
                'min_stock' => $variant->min_stock,
                'units_per_carton' => $variant->units_per_carton,
                ...$variant->only(\App\Http\Requests\Admin\Concerns\MeasurementRules::FIELDS),
                'cost' => $canCost ? $variant->cost : null,
                'stock' => $variant->stock,
                'is_active' => $variant->is_active,
            ])->values(),
        ]);
    }

    public function update(ProductGroupRequest $request, ProductGroup $productGroup): RedirectResponse
    {
        $data = $request->validated();

        $summary = DB::transaction(function () use ($request, $data, $productGroup) {
            $productGroup->update($this->groupAttributes($data));

            if ($request->boolean('remove_image')) {
                $this->deleteImage($productGroup);
            }

            $this->storeImage($productGroup, $request->file('image'));

            $summary = null;
            if ($request->hasStructure()) {
                $this->saveOptions($productGroup, $request, $data);
                $summary = $this->syncStructure($productGroup, $data['variants']);
            }

            // Atribut kedua dihapus: nilai lamanya ikut dibuang supaya nama
            // varian tidak membawa atribut yang sudah tidak ada.
            if (! $productGroup->hasSecondOption()) {
                $productGroup->variants()->update(['option2' => null]);
            }

            $productGroup->syncVariants();

            return $summary;
        });

        $message = 'Produk induk diperbarui. Nama semua varian ikut disesuaikan.';
        if ($summary) {
            $message = collect([
                'Variasi disimpan.',
                $summary['created'] ? "{$summary['created']} varian baru dibuat." : null,
                $summary['deactivated'] ? "{$summary['deactivated']} varian dinonaktifkan (stok dan riwayatnya tetap ada)." : null,
            ])->filter()->implode(' ');
        }

        return redirect()
            ->route('admin.products.groups.show', $productGroup)
            ->with('success', $message);
    }

    /**
     * Tambah varian baru (SKU baru) ke produk yang sudah ada.
     */
    public function addVariants(Request $request, ProductGroup $productGroup): RedirectResponse
    {
        $data = $request->validate(
            ProductGroupRequest::variantRules('variants', $productGroup->hasSecondOption()),
            [],
            ProductGroupRequest::variantAttributes(),
        );

        $this->ensureUniqueCombinations($productGroup, $data['variants']);

        DB::transaction(function () use ($productGroup, $data) {
            foreach ($data['variants'] as $row) {
                $this->createVariant($productGroup, $row);
            }
        });

        return back()->with('success', count($data['variants']).' varian ditambahkan.');
    }

    /**
     * Jadikan barang yang sudah ada sebagai varian produk ini.
     *
     * Barangnya tetap baris yang sama: SKU, stok, barcode, lokasi, dan
     * seluruh riwayat mutasinya tidak berubah. Yang berubah hanya induk,
     * atribut varian, dan nama tampilannya.
     */
    public function attach(Request $request, ProductGroup $productGroup): RedirectResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', TenantRule::exists('products', 'id')
                ->whereNull('product_group_id')
                ->where('type', Product::TYPE_SINGLE)],
            'option1' => ['required', 'string', 'max:100'],
            'option2' => [$productGroup->hasSecondOption() ? 'required' : 'nullable', 'string', 'max:100'],
        ], [
            'product_id.exists' => 'Barang ini sudah punya induk atau berupa paket bundling.',
        ], [
            'product_id' => 'barang',
            'option1' => $productGroup->option1_name,
            'option2' => $productGroup->option2_name ?? 'atribut kedua',
        ]);

        $this->ensureUniqueCombinations($productGroup, [$data], 'option1');

        $product = Product::findOrFail($data['product_id']);
        $product->product_group_id = $productGroup->id;
        $product->option1 = trim($data['option1']);
        $product->option2 = $productGroup->hasSecondOption() ? trim((string) $data['option2']) : null;
        $product->setRelation('group', $productGroup);
        $product->fillFromGroup()->save();

        return back()->with('success', "{$product->sku} sekarang menjadi varian {$product->variantLabel()}.");
    }

    /**
     * Lepas varian dari induknya. Barangnya tetap ada sebagai barang tanpa
     * varian dengan nama lengkap yang terakhir.
     */
    public function detach(ProductGroup $productGroup, Product $product): RedirectResponse
    {
        abort_unless($product->product_group_id === $productGroup->id, 404);

        $product->update(['product_group_id' => null, 'option1' => null, 'option2' => null]);

        return back()->with('success', "{$product->sku} dilepas dari {$productGroup->name}. Barangnya tetap ada sebagai barang tanpa varian.");
    }

    /**
     * Hapus induknya saja. Varian tetap ada sebagai barang tanpa varian, jadi
     * tidak ada stok maupun dokumen yang ikut hilang.
     */
    public function destroy(ProductGroup $productGroup): RedirectResponse
    {
        DB::transaction(function () use ($productGroup) {
            $productGroup->variants()->update(['product_group_id' => null, 'option1' => null, 'option2' => null]);
            $this->deleteImage($productGroup);
            collect($productGroup->options['option1'] ?? [])->pluck('image_path')->filter()
                ->each(fn ($path) => Storage::disk('public')->delete($path));
            $productGroup->delete();
        });

        return redirect()
            ->route('admin.products.index')
            ->with('success', 'Produk induk dihapus. Variannya tetap ada sebagai barang biasa.');
    }

    /* ------------------------------------------------------------------- */

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function groupAttributes(array $data): array
    {
        return [
            'name' => trim($data['name']),
            'category' => filled($data['category'] ?? null) ? trim($data['category']) : null,
            'unit' => trim($data['unit']),
            'description' => $data['description'] ?? null,
            'option1_name' => trim($data['option1_name']),
            'option2_name' => filled($data['option2_name'] ?? null) ? trim($data['option2_name']) : null,
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function createVariant(ProductGroup $group, array $row): Product
    {
        $product = new Product([
            'sku' => Str::upper(trim($row['sku'])),
            'barcode' => filled($row['barcode'] ?? null) ? trim($row['barcode']) : null,
            'unit' => $group->unit,
            'location' => filled($row['location'] ?? null) ? trim($row['location']) : null,
            'min_stock' => (int) ($row['min_stock'] ?? 0),
            'units_per_carton' => filled($row['units_per_carton'] ?? null) ? (int) $row['units_per_carton'] : null,
            ...array_intersect_key($row, array_flip(\App\Http\Requests\Admin\Concerns\MeasurementRules::FIELDS)),
            // HPP opsional, hanya dari yang boleh membuka Ringkasan Bisnis.
            'cost' => auth()->user()?->can('fields.cost') && isset($row['cost']) ? $row['cost'] : null,
            'is_active' => $group->is_active && ($row['enabled'] ?? true),
            'type' => Product::TYPE_SINGLE,
            'option1' => trim($row['option1']),
            'option2' => $group->hasSecondOption() ? trim((string) ($row['option2'] ?? '')) : null,
        ]);

        $product->product_group_id = $group->id;
        $product->setRelation('group', $group);
        $product->fillFromGroup();

        if (($row['image'] ?? null) instanceof UploadedFile) {
            $product->replaceImage($row['image']);
        }

        $product->save();

        return $product;
    }

    /**
     * Simpan tabel variasi dari formulir ubah produk.
     *
     * Baris ber-id memperbarui varian yang sama (SKU, stok, dan riwayatnya
     * tetap), baris tanpa id menjadi SKU baru. Varian lama yang opsinya
     * dihapus atau barisnya dimatikan hanya dinonaktifkan, tidak pernah
     * dihapus, supaya dokumen dan mutasi lamanya tetap utuh. Stok tidak
     * pernah disentuh.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{created: int, deactivated: int}
     */
    protected function syncStructure(ProductGroup $group, array $rows): array
    {
        $existing = $group->variants()->get()->keyBy('id');
        $canCost = (bool) auth()->user()?->can('fields.cost');
        $created = 0;
        $deactivated = 0;
        $kept = [];

        foreach ($rows as $row) {
            $variant = $row['id'] ? $existing->get($row['id']) : null;

            if (! $variant) {
                $this->createVariant($group, $row);
                $created++;

                continue;
            }

            $kept[] = $variant->id;
            $wasActive = $variant->is_active;

            $variant->fill([
                'sku' => Str::upper(trim($row['sku'])),
                'barcode' => filled($row['barcode'] ?? null) ? trim($row['barcode']) : null,
                'location' => filled($row['location'] ?? null) ? trim($row['location']) : null,
                'min_stock' => (int) ($row['min_stock'] ?? 0),
                'units_per_carton' => filled($row['units_per_carton'] ?? null) ? (int) $row['units_per_carton'] : null,
                // Kolom berat/ukuran yang tidak dikirim tidak diubah.
                ...array_intersect_key($row, array_flip(\App\Http\Requests\Admin\Concerns\MeasurementRules::FIELDS)),
                'option1' => trim($row['option1']),
                'option2' => $group->hasSecondOption() ? trim((string) ($row['option2'] ?? '')) : null,
                'is_active' => (bool) ($row['enabled'] ?? true),
            ]);

            if ($canCost && array_key_exists('cost', $row)) {
                $variant->cost = $row['cost'];
            }

            $variant->setRelation('group', $group);
            $variant->fillFromGroup()->save();

            if ($wasActive && ! $variant->is_active) {
                $deactivated++;
            }
        }

        foreach ($existing->except($kept) as $variant) {
            if ($variant->is_active) {
                $variant->update(['is_active' => false]);
                $deactivated++;
            }
        }

        return ['created' => $created, 'deactivated' => $deactivated];
    }

    /**
     * Simpan urutan opsi tiap variasi dan foto per opsi variasi pertama.
     *
     * Opsi yang tidak dikirim dibaca dari baris varian, jadi permintaan lama
     * (tanpa daftar opsi) tetap menghasilkan daftar yang benar.
     *
     * @param  array<string, mixed>  $data
     */
    protected function saveOptions(ProductGroup $group, Request $request, array $data): void
    {
        $second = $group->hasSecondOption();
        $rows = collect($data['variants'] ?? []);
        $oldImages = collect($group->options['option1'] ?? [])
            ->filter(fn ($option) => filled($option['image_path'] ?? null))
            ->mapWithKeys(fn ($option) => [mb_strtolower((string) $option['value']) => $option['image_path']]);

        $values = function (string $key, string $field) use ($data, $rows) {
            $listed = collect($data[$key] ?? [])->pluck('value');

            return $listed->merge($rows->pluck($field))
                ->map(fn ($value) => trim((string) $value))
                ->filter(fn ($value) => $value !== '')
                ->unique(fn ($value) => mb_strtolower($value))
                ->values();
        };

        $sent = collect($data['options1'] ?? [])->values();
        $option1 = $values('options1', 'option1')->map(function (string $value) use ($sent, $request, $oldImages, $group) {
            $index = $sent->search(fn ($option) => mb_strtolower($option['value']) === mb_strtolower($value));
            $option = $index === false ? [] : $sent[$index];
            $original = mb_strtolower((string) ($option['original'] ?? $value));
            $path = $oldImages->get($original);

            $file = $index === false ? null : $request->file("options1.{$index}.image");
            if ($file instanceof UploadedFile) {
                $path = $file->store(\App\Tenancy\TenantContext::current()->storageDir('product-groups'), 'public');
            } elseif (filter_var($option['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $path = null;
            }

            return array_filter(['value' => $value, 'image_path' => $path], fn ($item) => $item !== null);
        })->all();

        $option2 = $second ? $values('options2', 'option2')->map(fn (string $value) => ['value' => $value])->all() : [];

        // Foto yang tidak dipakai lagi ikut dibuang dari disk.
        $used = collect($option1)->pluck('image_path')->filter();
        $oldImages->values()->diff($used)->each(fn ($path) => Storage::disk('public')->delete($path));

        $group->forceFill(['options' => ['option1' => $option1, 'option2' => $option2]])->save();
    }

    /**
     * Opsi tiap variasi untuk formulir: urutan, foto per opsi, dan jumlah
     * varian aktif yang memakainya.
     *
     * @return array<string, mixed>
     */
    protected function optionsPayload(ProductGroup $group): array
    {
        $group->loadMissing('variants');
        $images = $group->frontendAttributes()['option_images'];

        return [
            'option1' => collect($group->optionValues(1))->map(fn ($value) => [
                'value' => $value,
                'image_url' => ((array) $images)[$value] ?? null,
            ])->values(),
            'option2' => collect($group->optionValues(2))->map(fn ($value) => ['value' => $value])->values(),
        ];
    }

    /**
     * Kombinasi atribut tidak boleh kembar di dalam satu produk: dua SKU yang
     * sama-sama "Merah / L" tidak bisa dibedakan saat dipilih.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    protected function ensureUniqueCombinations(ProductGroup $group, array $rows, string $field = 'variants'): void
    {
        $existing = $group->variants()->get(['option1', 'option2'])
            ->map(fn (Product $variant) => Str::lower(ProductGroup::label($variant->option1, $variant->option2)));

        foreach ($rows as $row) {
            $label = ProductGroup::label($row['option1'] ?? null, $group->hasSecondOption() ? ($row['option2'] ?? null) : null);

            if ($existing->contains(Str::lower($label))) {
                throw ValidationException::withMessages([
                    $field => "Varian {$label} sudah ada di {$group->name}.",
                ]);
            }

            $existing->push(Str::lower($label));
        }
    }

    protected function storeImage(ProductGroup $group, ?UploadedFile $image): void
    {
        if (! $image) {
            return;
        }

        $this->deleteImage($group);
        $group->update(['image_path' => $image->store(\App\Tenancy\TenantContext::current()->storageDir('product-groups'), 'public')]);
    }

    protected function deleteImage(ProductGroup $group): void
    {
        if ($group->image_path) {
            Storage::disk('public')->delete($group->image_path);
            $group->update(['image_path' => null]);
        }
    }
}
