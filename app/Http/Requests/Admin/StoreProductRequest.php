<?php

namespace App\Http\Requests\Admin;

use App\Tenancy\TenantRule;
use App\Http\Requests\Admin\Concerns\ValidatesBundleRecipe;
use App\Http\Requests\Admin\Concerns\MeasurementRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class StoreProductRequest extends FormRequest
{
    use ValidatesBundleRecipe;

    public function authorize(): bool
    {
        return $this->user()->can('products.create');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'sku' => ['required', 'string', 'max:64', TenantRule::unique('products', 'sku')],
            'barcode' => ['nullable', 'string', 'max:64', TenantRule::unique('products', 'barcode')],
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
        ] + $this->recipeRules();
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
            'image' => 'gambar barang',
        ];
    }
}
