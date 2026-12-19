<?php

namespace App\Http\Requests\Admin;

use App\Tenancy\TenantRule;
use App\Models\ProductGroup;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Formulir produk induk beserta variasinya.
 *
 * Saat membuat, varian-variannya ikut dikirim sekaligus. Saat mengubah,
 * varian boleh ikut dikirim (structure=1): opsi variasi, tabel kombinasi,
 * dan isian per varian disimpan bersamaan seperti di Seller Centre
 * marketplace. Tanpa structure, hanya data induknya yang diubah.
 */
class ProductGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can($this->isCreating() ? 'products.create' : 'products.update');
    }

    protected function isCreating(): bool
    {
        return $this->route('product_group') === null;
    }

    /** Apakah tabel variasi ikut dikirim (selalu saat membuat). */
    public function hasStructure(): bool
    {
        return $this->isCreating() || $this->boolean('structure');
    }

    protected function group(): ?ProductGroup
    {
        $group = $this->route('product_group');

        return $group instanceof ProductGroup ? $group : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:200'],
            'category' => ['nullable', 'string', 'max:100'],
            'unit' => ['required', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:2000'],
            'option1_name' => ['required', 'string', 'max:50'],
            'option2_name' => ['nullable', 'string', 'max:50', 'different:option1_name'],
            'image' => ['nullable', 'image', 'max:4096'],
            'remove_image' => ['nullable', 'boolean'],
            'is_active' => ['boolean'],
        ];

        if ($this->hasStructure()) {
            $rules += static::variantRules('variants', filled($this->input('option2_name')));
            $rules += static::optionRules();
        }

        if (($group = $this->group()) && $this->hasStructure()) {
            // Varian yang sudah ada boleh mempertahankan SKU dan barcodenya.
            $own = $group->variants()->pluck('id')->all();
            $rules['variants.*.sku'] = ['distinct:ignore_case'];
            $rules['variants.*.barcode'] = ['distinct'];

            foreach ((array) $this->input('variants', []) as $index => $row) {
                $id = is_array($row) ? (int) ($row['id'] ?? 0) : 0;
                $rules["variants.{$index}.id"] = ['nullable', 'integer', Rule::in($own)];
                $rules["variants.{$index}.sku"] = ['required', 'string', 'max:64', TenantRule::unique('products', 'sku')->ignore($id ?: null)];
                $rules["variants.{$index}.barcode"] = ['nullable', 'string', 'max:64', TenantRule::unique('products', 'barcode')->ignore($id ?: null)];
            }
        }

        return $rules;
    }

    /**
     * Aturan baris varian baru. Dipakai juga oleh form tambah varian.
     *
     * @return array<string, mixed>
     */
    public static function variantRules(string $key, bool $hasSecondOption): array
    {
        return [
            $key => ['required', 'array', 'min:1', 'max:200'],
            "{$key}.*.option1" => ['required', 'string', 'max:100'],
            "{$key}.*.option2" => [$hasSecondOption ? 'required' : 'nullable', 'string', 'max:100'],
            "{$key}.*.sku" => ['required', 'string', 'max:64', 'distinct:ignore_case', TenantRule::unique('products', 'sku')],
            "{$key}.*.barcode" => ['nullable', 'string', 'max:64', 'distinct', TenantRule::unique('products', 'barcode')],
            "{$key}.*.location" => ['nullable', 'string', 'max:100'],
            "{$key}.*.min_stock" => ['nullable', 'integer', 'min:0', 'max:1000000'],
            "{$key}.*.units_per_carton" => ['nullable', 'integer', 'min:1', 'max:100000'],
            ...\App\Http\Requests\Admin\Concerns\MeasurementRules::rules("{$key}.*."),
            "{$key}.*.enabled" => ['nullable', 'boolean'],
            "{$key}.*.cost" => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            "{$key}.*.image" => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ];
    }

    /**
     * Daftar opsi tiap variasi beserta foto per opsi variasi pertama.
     *
     * @return array<string, mixed>
     */
    public static function optionRules(): array
    {
        return [
            'options1' => ['nullable', 'array', 'max:100'],
            'options1.*.value' => ['required', 'string', 'max:100'],
            'options1.*.original' => ['nullable', 'string', 'max:100'],
            'options1.*.image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'options1.*.remove_image' => ['nullable', 'boolean'],
            'options2' => ['nullable', 'array', 'max:100'],
            'options2.*.value' => ['required', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function variantAttributes(): array
    {
        return [
            'variants' => 'varian',
            'variants.*.option1' => 'atribut varian',
            'variants.*.option2' => 'atribut kedua',
            'variants.*.sku' => 'SKU varian',
            'variants.*.barcode' => 'barcode varian',
            'variants.*.location' => 'lokasi rak',
            'variants.*.min_stock' => 'stok minimum',
            'variants.*.units_per_carton' => 'isi per koli',
            ...\App\Http\Requests\Admin\Concerns\MeasurementRules::attributes('variants.*.'),
            'options1.*.value' => 'opsi variasi 1',
            'options1.*.image' => 'foto opsi variasi',
            'options2.*.value' => 'opsi variasi 2',
            'variants.*.cost' => 'HPP varian',
            'variants.*.image' => 'gambar varian',
        ];
    }

    protected function prepareForValidation(): void
    {
        $merge = [
            'is_active' => $this->has('is_active') ? $this->boolean('is_active') : true,
        ];

        if (is_array($this->input('variants'))) {
            $merge['variants'] = collect($this->input('variants'))
                ->map(fn ($row) => is_array($row) ? array_merge($row, [
                    'id' => filled($row['id'] ?? null) ? (int) $row['id'] : null,
                    'sku' => Str::upper(trim((string) ($row['sku'] ?? ''))),
                    'barcode' => filled($row['barcode'] ?? null) ? trim((string) $row['barcode']) : null,
                    'min_stock' => filled($row['min_stock'] ?? null) ? $row['min_stock'] : 0,
                    'units_per_carton' => filled($row['units_per_carton'] ?? null) ? $row['units_per_carton'] : null,
                    ...\App\Http\Requests\Admin\Concerns\MeasurementRules::normalize($row),
                    'cost' => filled($row['cost'] ?? null) ? \App\Support\Money::parse($row['cost']) : null,
                    'enabled' => array_key_exists('enabled', $row) ? filter_var($row['enabled'], FILTER_VALIDATE_BOOLEAN) : true,
                ]) : $row)
                // Kombinasi baru yang dimatikan tidak perlu dibuat sama sekali.
                ->reject(fn ($row) => is_array($row) && ! $row['enabled'] && $row['id'] === null)
                ->values()
                ->all();
        }

        foreach (['options1', 'options2'] as $key) {
            if (is_array($this->input($key))) {
                $merge[$key] = collect($this->input($key))
                    ->filter(fn ($option) => is_array($option) && trim((string) ($option['value'] ?? '')) !== '')
                    ->map(fn ($option) => array_merge($option, ['value' => trim((string) $option['value'])]))
                    ->values()
                    ->all();
            }
        }

        $this->merge($merge);
    }

    /**
     * Kombinasi atribut tidak boleh kembar di dalam satu produk.
     */
    public function withValidator(Validator $validator): void
    {
        if (! $this->hasStructure()) {
            return;
        }

        $validator->after(function (Validator $validator) {
            $second = filled($this->input('option2_name'));
            $seen = [];

            // Varian lama yang tidak ikut dikirim tetap memegang kombinasinya.
            if ($group = $this->group()) {
                $sent = collect((array) $this->input('variants', []))->pluck('id')->filter()->all();
                $group->variants()->whereNotIn('id', $sent)->get(['option1', 'option2'])
                    ->each(function ($variant) use (&$seen, $second) {
                        $seen[Str::lower(ProductGroup::label($variant->option1, $second ? $variant->option2 : null))] = true;
                    });
            }

            foreach (['options1', 'options2'] as $key) {
                $values = [];
                foreach ((array) $this->input($key, []) as $index => $option) {
                    $value = Str::lower((string) ($option['value'] ?? ''));
                    if (isset($values[$value])) {
                        $validator->errors()->add("{$key}.{$index}.value", 'Opsi variasi ini ditulis lebih dari sekali.');
                    }
                    $values[$value] = true;
                }
            }

            foreach ((array) $this->input('variants', []) as $index => $row) {
                $label = Str::lower(ProductGroup::label($row['option1'] ?? null, $second ? ($row['option2'] ?? null) : null));

                if ($label !== '' && isset($seen[$label])) {
                    $validator->errors()->add("variants.{$index}.option1", 'Kombinasi varian ini muncul lebih dari sekali.');
                }

                $seen[$label] = true;
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'nama produk',
            'category' => 'kategori',
            'unit' => 'satuan',
            'description' => 'deskripsi',
            'option1_name' => 'nama atribut pertama',
            'option2_name' => 'nama atribut kedua',
            'image' => 'gambar',
        ] + static::variantAttributes();
    }
}
