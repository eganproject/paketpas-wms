<?php

namespace App\Http\Requests\Admin;

use App\Models\Product;
use App\Tenancy\TenantRule;
use App\Http\Requests\Admin\Concerns\RejectsBundleLines;
use Illuminate\Foundation\Http\FormRequest;

class StoreInboundRequest extends FormRequest
{
    use RejectsBundleLines;

    protected function bundleLineAction(): string
    {
        return 'penerimaan barang';
    }

    public function authorize(): bool
    {
        return $this->user()->can('inbounds.create');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date'],
            'warehouse_id' => \App\Models\Warehouse::rule(),
            // Pengaturan Modul › Barang Masuk: klien bisa mewajibkan pemasok.
            'supplier_id' => [module_setting('inbounds.require_supplier') ? 'required' : 'nullable', 'integer', TenantRule::exists('suppliers')],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', TenantRule::exists('products')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.carton_quantity' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'items.*.loose_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            // Selalu diisi ulang dari master barang di prepareForValidation.
            'items.*.units_per_carton' => ['nullable', 'integer', 'min:1'],
            'items.*.damaged_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'items.*.note' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Yang rusak adalah bagian dari yang diterima, bukan tambahan di luarnya.
     *
     * Diperiksa di sini, bukan lewat aturan lte: pesannya jadi menyebut baris
     * yang mana, dan aturan bawaan tidak menangani rujukan antar baris berindeks
     * dengan andal.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $this->rejectBundleLines($validator);

            foreach ($this->input('items', []) as $index => $item) {
                if ((int) ($item['carton_quantity'] ?? 0) > 0 && empty($item['units_per_carton'])) {
                    $validator->errors()->add(
                        "items.{$index}.carton_quantity",
                        'Isi per koli barang ini belum diatur di master barang. Atur dulu, atau isi jumlahnya dalam pcs.',
                    );
                }

                $damaged = (int) ($item['damaged_quantity'] ?? 0);

                if ($damaged > (int) ($item['quantity'] ?? 0)) {
                    $validator->errors()->add(
                        "items.{$index}.damaged_quantity",
                        'Jumlah rusak tidak boleh melebihi jumlah yang diterima.',
                    );
                }
            }
        });
    }

    /**
     * Baris kosong dari form dinamis dibuang sebelum divalidasi.
     */
    protected function prepareForValidation(): void
    {
        $items = collect($this->input('items', []))
            ->filter(fn ($item) => is_array($item) && filled($item['product_id'] ?? null))
            ->values();

        // Baris yang diterima per koli: jumlah total (pcs) dihitung di sini dari
        // koli × isi per koli + pcs lepas, memakai isi per koli dari master
        // barang, bukan angka kiriman browser.
        $perCarton = Product::query()
            ->whereIn('id', $items->pluck('product_id')->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->all())
            ->pluck('units_per_carton', 'id');

        $items = $items->map(function (array $item) use ($perCarton) {
            $cartons = is_numeric($item['carton_quantity'] ?? null) ? (int) $item['carton_quantity'] : 0;
            $per = (int) ($perCarton[(int) $item['product_id']] ?? 0);

            if ($cartons <= 0) {
                return array_merge($item, ['carton_quantity' => 0, 'loose_quantity' => 0, 'units_per_carton' => null]);
            }

            $loose = is_numeric($item['loose_quantity'] ?? null) ? max(0, (int) $item['loose_quantity']) : 0;

            return array_merge($item, [
                'carton_quantity' => $cartons,
                'loose_quantity' => $loose,
                'units_per_carton' => $per ?: null,
                'quantity' => $per ? $cartons * $per + $loose : ($item['quantity'] ?? null),
            ]);
        })->all();

        $this->merge(['items' => $items]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => 'Tambahkan minimal satu baris barang.',
            'items.min' => 'Tambahkan minimal satu baris barang.',
            'items.*.product_id.required' => 'Barang pada salah satu baris belum dipilih.',
            'items.*.quantity.min' => 'Jumlah pada setiap baris minimal 1.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'date' => 'tanggal',
            'warehouse_id' => 'gudang',
            'supplier_id' => 'pemasok',
            'reference' => 'nomor referensi',
            'note' => 'catatan',
            'items.*.carton_quantity' => 'jumlah koli',
            'items.*.loose_quantity' => 'pcs lepas',
        ];
    }
}
