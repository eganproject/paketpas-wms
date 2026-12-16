<?php

namespace App\Http\Controllers\Admin\Manufacturing;

use App\Http\Controllers\Controller;
use App\Models\Bom;
use App\Models\Material;
use App\Models\Product;
use App\Support\Listing;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class BomController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:boms.view', only: ['index', 'show']),
            new Middleware('can:boms.update', only: ['create', 'store', 'edit', 'update', 'destroy']),
        ];
    }

    public function index(Request $request): View
    {
        $term = $request->string('search')->trim()->value();

        $boms = Bom::query()
            ->with(['product:id,sku,name,unit,cost,stock', 'items.material:id,code,name,unit,cost'])
            ->withCount('items')
            ->when($term, fn ($query) => $query->whereHas('product', fn ($query) => $query->whereLike('name', "%{$term}%")->orWhereLike('sku', "%{$term}%")))
            // Resep mana saja yang memakai satu bahan (mis. sebelum mengganti kain).
            ->when($request->integer('material'), fn ($query, int $material) => $query->whereHas('items', fn ($items) => $items->where('material_id', $material)))
            ->latest('id')
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        return view('admin.boms.index', [
            'boms' => $boms,
            'materials' => Material::query()->orderBy('name')->get(['id', 'code', 'name']),
        ]);
    }

    public function create(Request $request): View
    {
        return view('admin.boms.create', $this->formData(null) + ['selected' => $request->integer('product') ?: null]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $bom = DB::transaction(function () use ($data) {
            $bom = Bom::create(collect($data)->except('items')->all());
            $bom->items()->createMany($data['items']);

            return $bom;
        });

        return redirect()->route('admin.boms.show', $bom)->with('success', 'Resep tersimpan.');
    }

    public function show(Bom $bom): View
    {
        $bom->load(['product:id,sku,name,unit,cost,stock', 'items.material:id,code,name,unit,cost,stock']);

        return view('admin.boms.show', ['bom' => $bom]);
    }

    public function edit(Bom $bom): View
    {
        return view('admin.boms.edit', $this->formData($bom));
    }

    public function update(Request $request, Bom $bom): RedirectResponse
    {
        $data = $this->validated($request, $bom);
        DB::transaction(function () use ($bom, $data) {
            $bom->update(collect($data)->except(['items', 'product_id'])->all());
            $bom->items()->delete();
            $bom->items()->createMany($data['items']);
        });

        return redirect()->route('admin.boms.show', $bom)->with('success', 'Resep diperbarui. Perintah produksi yang sudah dibuat tidak berubah.');
    }

    public function destroy(Bom $bom): RedirectResponse
    {
        $bom->delete();

        return redirect()->route('admin.boms.index')->with('success', 'Resep dihapus.');
    }

    /** @return array<string, mixed> */
    protected function formData(?Bom $bom): array
    {
        $bom?->load(['product:id,sku,name,unit', 'items.material:id,code,name,unit,cost']);
        $taken = Bom::query()->when($bom, fn ($query) => $query->whereKeyNot($bom->id))->pluck('product_id');

        return [
            'bom' => $bom,
            'products' => Product::query()->where('type', Product::TYPE_SINGLE)->where('is_active', true)
                ->whereNotIn('id', $taken)->orderBy('name')->get(['id', 'sku', 'name', 'unit']),
            'materials' => Material::query()->where('is_active', true)
                ->orWhereIn('id', $bom?->items->pluck('material_id') ?? [])
                ->orderBy('name')->get(['id', 'code', 'name', 'unit', 'cost']),
        ];
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request, ?Bom $bom): array
    {
        $tenant = TenantContext::current()->require();
        $data = $request->validate([
            'product_id' => [$bom ? 'nullable' : 'required', 'integer',
                Rule::exists('products', 'id')->where('tenant_id', $tenant)->where('type', Product::TYPE_SINGLE),
                Rule::unique('boms', 'product_id')->where('tenant_id', $tenant)->ignore($bom?->id)],
            'output_quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'extra_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.material_id' => ['required', 'integer', 'distinct', Rule::exists('materials', 'id')->where('tenant_id', $tenant)],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:9999999'],
        ], [
            'product_id.unique' => 'Barang ini sudah punya resep. Ubah resep yang ada.',
            'items.required' => 'Tambahkan minimal satu bahan.',
            'items.*.material_id.distinct' => 'Bahan yang sama dipilih dua kali.',
        ], ['product_id' => 'barang jadi', 'output_quantity' => 'jumlah hasil', 'items.*.quantity' => 'jumlah bahan']);

        $data['extra_cost'] = (float) ($data['extra_cost'] ?? 0);
        $data['items'] = collect($data['items'])->map(fn ($item) => [
            'material_id' => (int) $item['material_id'],
            'quantity' => round((float) $item['quantity'], 4),
        ])->values()->all();

        if ($bom) {
            unset($data['product_id']);
        }

        return $data;
    }
}
