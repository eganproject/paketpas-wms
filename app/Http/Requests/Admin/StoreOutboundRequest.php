<?php

namespace App\Http\Requests\Admin;

use App\Tenancy\TenantRule;
use App\Models\Outbound;
use App\Models\ShipmentOrder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOutboundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('outbounds.create');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isMarketplace = $this->input('type') === Outbound::TYPE_MARKETPLACE;

        return [
            'date' => ['required', 'date'],
            'warehouse_id' => \App\Models\Warehouse::rule(),
            'type' => ['required', Rule::in([Outbound::TYPE_REGULAR, Outbound::TYPE_MARKETPLACE])],
            'recipient' => ['required', 'string', 'max:255'],

            // Marketplace wajib punya nomor resi, karena itu yang nanti
            // diverifikasi lewat scan. Nama marketplace-nya dibaca dari
            // pesanan gudang yang tertaut, tidak diketik di sini.
            'tracking_number' => [
                Rule::requiredIf($isMarketplace),
                'nullable',
                'string',
                'max:100',
                TenantRule::unique('outbounds', 'tracking_number'),
            ],

            'note' => ['nullable', 'string', 'max:1000'],
            // Pengaturan Modul › Penjualan & Harga: harga jual bisa diwajibkan
            // untuk penjualan manual, hanya bagi yang boleh melihat harga jual.
            'sale_amount' => [
                Rule::requiredIf(fn () => $this->input('type') !== Outbound::TYPE_MARKETPLACE
                    && module_setting('sales.require_sale_amount')
                    && \App\Access\FieldAccess::allows($this->user(), 'selling_price')),
                'nullable', 'numeric', 'min:0', 'max:9999999999',
            ],

            // Baris barang boleh dikosongkan bila resinya sudah ada di pesanan
            // gudang — isinya diambil otomatis saat scan resi — atau bila
            // dokumennya memang hanya berisi paket.
            'items' => [
                $this->resiExistsInImport() || filled($this->input('bundles')) ? 'nullable' : 'required',
                'array',
            ],
            'items.*.product_id' => ['required', 'integer', TenantRule::exists('products')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.note' => ['nullable', 'string', 'max:255'],

            // Paket bundling dipesan sebagai barisnya sendiri, lalu dipecah
            // menjadi barang saat disimpan. Dokumen pengiriman adalah satu-satunya
            // dokumen tempat paket boleh muncul.
            'bundles' => ['nullable', 'array'],
            'bundles.*.bundle_id' => ['required', 'integer', 'distinct', TenantRule::exists('products')],
            'bundles.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
        ];
    }

    /**
     * Baris yang dipesan sebagai paket harus benar-benar paket.
     *
     * Diperiksa dengan satu kueri untuk seluruh baris. Kesalahannya
     * ditempelkan pada barisnya masing-masing supaya editor menyorot baris
     * yang salah, bukan menampilkan satu pesan di kepala formulir.
     */
    public function withValidator(\Illuminate\Contracts\Validation\Validator $validator): void
    {
        $validator->after(function (\Illuminate\Contracts\Validation\Validator $validator) {
            $ids = collect($this->input('bundles', []))
                ->pluck('bundle_id')
                ->filter()
                ->map(fn ($id) => (int) $id);

            if ($ids->isEmpty()) {
                return;
            }

            $bundles = \App\Models\Product::bundles()->whereIn('id', $ids->unique())->pluck('id');

            foreach ($ids as $index => $id) {
                if (! $bundles->contains($id)) {
                    $validator->errors()->add(
                        "bundles.{$index}.bundle_id",
                        'Baris ini bukan paket bundling. Pilih barangnya lewat baris barang biasa.',
                    );
                }
            }
        });
    }

    /**
     * Nomor resi yang diketik sudah pernah diimport dari TikTok Shop?
     */
    protected function resiExistsInImport(): bool
    {
        return $this->input('type') === Outbound::TYPE_MARKETPLACE
            && ShipmentOrder::findByTrackingNumber($this->input('tracking_number')) !== null;
    }

    protected function prepareForValidation(): void
    {
        $items = collect($this->input('items', []))
            ->filter(fn ($item) => filled($item['product_id'] ?? null))
            ->values()
            ->all();

        $bundles = collect($this->input('bundles', []))
            ->filter(fn ($row) => filled($row['bundle_id'] ?? null))
            ->values()
            ->all();

        // Jenis dokumen tidak dipilih di form. Dokumen baru selalu penjualan
        // manual; dokumen pesanan marketplace hanya dibuat QC Kemas, dan saat
        // diubah jenisnya tetap seperti semula.
        $existing = $this->route('outbound');
        $type = $existing instanceof Outbound ? $existing->type : Outbound::TYPE_REGULAR;

        $payload = ['items' => $items, 'bundles' => $bundles, 'type' => $type];

        // Harga jual hanya untuk penjualan manual; pesanan marketplace
        // membawa harganya sendiri dari data import TikTok.
        $payload['sale_amount'] = $type === Outbound::TYPE_REGULAR && filled($this->input('sale_amount'))
            ? \App\Support\Money::parse($this->input('sale_amount'))
            : null;

        // Data marketplace tidak relevan untuk pengiriman reguler.
        if ($type !== Outbound::TYPE_MARKETPLACE) {
            $payload['tracking_number'] = null;
        } else {
            $payload['tracking_number'] = trim((string) $this->input('tracking_number')) ?: null;
        }

        $this->merge($payload);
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
            'tracking_number.required' => 'Nomor resi wajib diisi untuk pengiriman marketplace.',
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
            'type' => 'jenis pengiriman',
            'recipient' => 'penerima',
            'tracking_number' => 'nomor resi',
            'note' => 'catatan',
            'sale_amount' => 'total harga jual',
        ];
    }
}
