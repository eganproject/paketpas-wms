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
            // Modul Batch & Kedaluwarsa: kode batch dan tanggal kedaluwarsa.
            'items.*.lot_code' => [$this->lotsEnabled() && module_setting('lots.require_inbound') ? 'required' : 'nullable', 'string', 'max:60'],
            'items.*.expiry_date' => [$this->lotsEnabled() && module_setting('lots.require_expiry') ? 'required' : 'nullable', 'date'],
            // Modul Lokasi Rak: rak tujuan barang layak jual (putaway langsung).
            'items.*.location_id' => [
                $this->locationsEnabled() && module_setting('locations.require_inbound') ? 'required' : 'nullable',
                'integer',
                TenantRule::exists('warehouse_locations')->where('is_active', true),
            ],
        ];
    }

    protected function lotsEnabled(): bool
    {
        return app(\App\Lots\LotLedger::class)->enabled();
    }

    protected function locationsEnabled(): bool
    {
        return app(\App\Locations\LocationLedger::class)->enabled();
    }

    /** Lokasi rak harus milik gudang dokumen ini. */
    protected function checkLocations($validator): void
    {
        $ids = collect($this->input('items', []))->pluck('location_id')->filter()->map(fn ($id) => (int) $id)->unique();

        if ($ids->isEmpty()) {
            return;
        }

        $warehouseId = (int) ($this->input('warehouse_id')
            ?: $this->route('inbound')?->warehouse_id
            ?: \App\Models\Warehouse::defaultId());
        $valid = \App\Models\WarehouseLocation::query()->whereKey($ids->all())->where('warehouse_id', $warehouseId)->pluck('id')->all();

        foreach ($this->input('items', []) as $index => $item) {
            if (filled($item['location_id'] ?? null) && ! in_array((int) $item['location_id'], $valid, true)) {
                $validator->errors()->add("items.{$index}.location_id", 'Lokasi rak ini bukan milik gudang yang dipilih.');
            }
        }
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
            $this->checkLocations($validator);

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

        $locations = $this->locationsEnabled();
        $lots = $this->lotsEnabled();

        $items = $items->map(function (array $item) use ($perCarton, $locations, $lots) {
            // Modul Lokasi Rak mati: lokasi dari form diabaikan.
            $item['location_id'] = $locations && filled($item['location_id'] ?? null) ? $item['location_id'] : null;
            // Modul Batch mati: batch dari form diabaikan. Kode batch huruf besar.
            $item['lot_code'] = $lots && filled($item['lot_code'] ?? null) ? \App\Lots\LotLedger::normalizeCode($item['lot_code']) : null;
            $item['expiry_date'] = $lots && filled($item['expiry_date'] ?? null) ? $item['expiry_date'] : null;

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
            'items.*.location_id' => 'lokasi rak',
            'items.*.lot_code' => 'kode batch',
            'items.*.expiry_date' => 'tanggal kedaluwarsa',
            'supplier_id' => 'pemasok',
            'reference' => 'nomor referensi',
            'note' => 'catatan',
            'items.*.carton_quantity' => 'jumlah koli',
            'items.*.loose_quantity' => 'pcs lepas',
        ];
    }
}
