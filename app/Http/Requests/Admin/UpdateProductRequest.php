<?php

namespace App\Http\Requests\Admin;

use App\Tenancy\TenantRule;
use App\Http\Requests\Admin\Concerns\ValidatesBundleRecipe;
use App\Http\Requests\Admin\Concerns\MeasurementRules;
use App\Models\Product;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UpdateProductRequest extends FormRequest
{
    use ValidatesBundleRecipe;

    public function authorize(): bool
    {
        return $this->user()->can('products.update');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $product = $this->route('product');
        $id = $product->id;

        /*
            Varian mengambil nama dan kategorinya dari produk induk. Yang bisa
            diubah di sini hanya nilai atribut variannya; nama lengkapnya
            dibentuk ulang dari induk saat disimpan.
        */
        $variantRules = $product->isVariant() ? [
            'name' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'option1' => ['required', 'string', 'max:100'],
            'option2' => [$product->group?->hasSecondOption() ? 'required' : 'nullable', 'string', 'max:100'],
        ] : [];

        return $variantRules + [
            'sku' => ['required', 'string', 'max:64', TenantRule::unique('products', 'sku')->ignore($id)],
            'barcode' => ['nullable', 'string', 'max:64', TenantRule::unique('products', 'barcode')->ignore($id)],
            'name' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'unit' => ['required', 'string', 'max:20'],
            // Isi satu koli dalam satuan di atas. Kosong: tidak diterima per koli.
            'units_per_carton' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            ...MeasurementRules::rules(),
            'location' => ['nullable', 'string', 'max:100'],
            'min_stock' => ['required', 'integer', 'min:0', 'max:1000000'],
            // HPP hanya ditulis oleh yang boleh melihat Ringkasan Bisnis; bagi yang
            // lain kolomnya tidak ada, dan HPP lama tidak boleh ikut terhapus.
            ...($this->user()?->can('fields.cost') ? ['cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999']] : []),
            'is_active' => ['boolean'],
            // Foto dari HP biasanya 2–5 MB; batas 4 MB cukup tanpa membebani hosting.
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'remove_image' => ['boolean'],
        ] + $this->recipeRules($id);
    }

    /**
     * Barang yang sudah punya jejak stok tidak boleh berubah menjadi paket.
     *
     * Paket tidak punya saldo, jadi begitu jenisnya berganti, saldo yang
     * tersisa menjadi yatim: tidak bisa lagi digerakkan karena tertahan
     * penjagaan di StockService, tidak bisa dihitung saat opname, dan
     * catatannya di tabel sinkronisasi pusat membeku pada angka terakhir —
     * terus dibaca sistem seberang seolah masih benar.
     *
     * Kosongkan dulu stoknya lewat dokumen pengeluaran bila memang barang itu
     * hendak dijadikan paket. Jejak mutasinya sendiri sudah cukup menjadi
     * alasan menolak: kartu stoknya akan menggantung tanpa saldo yang
     * menjelaskannya.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $product = $this->route('product');

            if ($product->isVariant()) {
                if ($this->wantsBundle()) {
                    $validator->errors()->add('type', 'Varian tidak bisa dijadikan paket bundling. Lepas dulu dari produk induknya.');
                }

                $this->validateUniqueVariant($validator, $product);

                return;
            }

            if (! $this->wantsBundle() || $product->isBundle()) {
                return;
            }

            if ($product->stock > 0 || $product->damaged_stock > 0) {
                $validator->errors()->add('type',
                    "{$product->sku} masih punya stok ({$product->stock} {$product->unit}). "
                    .'Kosongkan dulu lewat dokumen pengeluaran sebelum menjadikannya paket.');

                return;
            }

            if ($product->movements()->exists()) {
                $validator->errors()->add('type',
                    "{$product->sku} sudah punya riwayat pergerakan stok dan tidak bisa dijadikan paket. "
                    .'Buat paket sebagai barang baru, lalu nonaktifkan yang lama.');
            }
        });
    }

    /**
     * Dua varian di produk yang sama tidak boleh punya kombinasi atribut sama.
     */
    protected function validateUniqueVariant(Validator $validator, Product $product): void
    {
        $group = $product->group;
        $label = \Illuminate\Support\Str::lower(\App\Models\ProductGroup::label(
            $this->input('option1'),
            $group->hasSecondOption() ? $this->input('option2') : null,
        ));

        $taken = $group->variants()
            ->whereKeyNot($product->id)
            ->get(['option1', 'option2'])
            ->contains(fn (Product $sibling) => \Illuminate\Support\Str::lower(\App\Models\ProductGroup::label($sibling->option1, $sibling->option2)) === $label);

        if ($taken) {
            $validator->errors()->add('option1', 'Kombinasi varian ini sudah dipakai SKU lain di produk yang sama.');
        }
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'sku' => Str::upper(trim((string) $this->input('sku'))),
            'barcode' => filled($this->input('barcode')) ? trim((string) $this->input('barcode')) : null,
            'min_stock' => $this->input('min_stock', 0),
            // Tidak dikirim berarti tidak diubah; dikirim kosong/0 berarti dihapus.
            ...($this->exists('units_per_carton') ? ['units_per_carton' => ((int) $this->input('units_per_carton')) ?: null] : []),
            ...MeasurementRules::normalize($this->all()),
            'cost' => filled($this->input('cost')) ? \App\Support\Money::parse($this->input('cost')) : null,
            'is_active' => $this->boolean('is_active'),
            'remove_image' => $this->boolean('remove_image'),
            // Jenis yang tidak dikirim berarti tidak diubah — form lama dan
            // pembaruan sebagian tidak boleh diam-diam mengembalikan paket
            // menjadi barang biasa.
            'type' => $this->input('type', $this->route('product')->type ?? Product::TYPE_SINGLE),
        ]);

        $this->prepareRecipe();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->recipeMessages();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'sku' => 'SKU',
            'barcode' => 'barcode',
            'name' => 'nama barang',
            'category' => 'kategori',
            'unit' => 'satuan',
            'units_per_carton' => 'isi per koli',
            ...MeasurementRules::attributes(),
            'location' => 'lokasi rak',
            'min_stock' => 'stok minimum',
            'cost' => 'HPP',
            'option1' => $this->route('product')->group?->option1_name ?? 'atribut varian',
            'option2' => $this->route('product')->group?->option2_name ?? 'atribut kedua',
            'image' => 'gambar barang',
        ];
    }
}
