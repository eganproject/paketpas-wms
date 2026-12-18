<?php

namespace App\Automation;

use App\Billing\ModuleAccess;
use App\Inventory\Forecast\ForecastSettings;
use App\Inventory\Forecast\StockForecaster;
use App\Inventory\MaterialStock;
use App\Models\Material;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Purchasing\Purchasing;
use Illuminate\Support\Facades\DB;

/**
 * Restock otomatis: barang/bahan di bawah stok minimum -> draf PO per
 * pemasok langganan. Tidak pernah memesan sendiri: draf tetap diperiksa
 * dan dipesan (Pesan ke Pemasok) oleh orang, lalu dikirim ke pemasok lewat
 * PDF atau WhatsApp dari halaman PO.
 *
 * Draf otomatis yang masih draf untuk pemasok yang sama disambung (barisnya
 * ditambah), bukan dibuat baru. Barang yang sudah ada di PO terbuka (draf
 * maupun dipesan) dikurangkan dari kebutuhan, jadi tidak dipesan dua kali.
 */
class RestockPlanner implements Automation
{
    public const ORIGIN = 'auto_restock';

    public function __construct(
        private readonly Demand $demand,
        private readonly Purchasing $purchasing,
        private readonly ModuleAccess $modules,
        private readonly StockForecaster $forecaster,
    ) {}

    public function run(): array
    {
        $lookback = (int) module_setting('auto_restock.lookback_days');
        $cover = (int) module_setting('auto_restock.cover_days');
        $tenantId = \App\Tenancy\TenantContext::current()->require();

        /** @var array<string, array{type: string, id: int, label: string, quantity: float, price: ?float}> */
        $needs = [];

        $skipProduced = module_setting('auto_restock.skip_produced') === true
            && $this->modules->enabled($tenantId, ModuleAccess::PRODUCTION);
        $produced = $skipProduced ? $this->demand->productsWithBom() : [];
        $leadTime = null;

        if ($this->modules->enabled($tenantId, ModuleAccess::STOCK_FORECAST)) {
            $leadTime = ForecastSettings::current()->leadTimeDays;

            // Modul Prediksi Stok terbuka: pesan juga barang yang diramal habis
            // sebelum kiriman pemasok tiba (waktu tunggu + stok pengaman), bukan
            // hanya yang sudah di bawah minimum. Jumlahnya sama dengan saran di
            // halaman Prediksi Stok (sudah dikurangi PO dan produksi berjalan).
            foreach ($this->forecaster->rows(activeOnly: true) as $id => $row) {
                if (! isset($produced[$id]) && $row->needsOrder()) {
                    $needs["product:{$id}"] = $this->productNeed($id, $row->sku, $row->suggested, 'Prediksi: '.strtolower($row->daysLeftLabel()));
                }
            }
        } else {
            $onOrder = $this->demand->onOrder(PurchaseOrderItem::TYPE_PRODUCT);
            $inProduction = $this->demand->inProduction();

            foreach ($this->demand->thinProducts($lookback, $cover) as $id => $row) {
                if (isset($produced[$id])) {
                    continue;
                }

                $quantity = $row->suggested() - (int) ceil($onOrder[$id] ?? 0) - ($inProduction[$id] ?? 0);

                if ($quantity > 0) {
                    $needs["product:{$id}"] = $this->productNeed($id, $row->sku, $quantity);
                }
            }
        }

        if (module_setting('auto_restock.include_materials') === true && $this->modules->enabled($tenantId, ModuleAccess::MATERIALS)) {
            foreach ($this->materialNeeds($lookback, $cover) as $need) {
                $needs["material:{$need['id']}"] = $need;
            }
        }

        return $this->draft($needs, null, $leadTime);
    }

    /**
     * Draf PO untuk barang pilihan dengan jumlah tertentu (tombol "Buat draf
     * PO" di Prediksi Stok). Disambung ke draf otomatis pemasok yang sama
     * untuk gudang yang sama, jadi tidak ada PO kembar.
     *
     * @param  array<int, int>  $quantities  product_id => jumlah
     * @return array<string, mixed>
     */
    public function draftProducts(array $quantities, ?int $warehouseId = null, ?int $leadTimeDays = null): array
    {
        $skus = Product::query()->whereIn('id', array_keys($quantities))->pluck('sku', 'id');
        $needs = [];

        foreach ($quantities as $id => $quantity) {
            if ($quantity > 0 && isset($skus[$id])) {
                $needs["product:{$id}"] = $this->productNeed((int) $id, (string) $skus[$id], $quantity, 'Dari Prediksi Stok');
            }
        }

        return $this->draft($needs, $warehouseId, $leadTimeDays);
    }

    /** @return array{type: string, id: int, label: string, quantity: float, price: ?float, note: string} */
    private function productNeed(int $id, string $sku, int $quantity, string $note = 'Otomatis: di bawah stok minimum'): array
    {
        return ['type' => PurchaseOrderItem::TYPE_PRODUCT, 'id' => $id, 'label' => $sku, 'quantity' => (float) $quantity, 'price' => null, 'note' => $note];
    }

    /**
     * Bahan aktif dengan stok minimum yang saldo bebasnya (stok + sedang
     * dipesan - jatah produksi terbuka) sudah di/di bawah minimum.
     *
     * @return list<array{type: string, id: int, label: string, quantity: float, price: ?float}>
     */
    private function materialNeeds(int $lookback, int $cover): array
    {
        $onOrder = $this->demand->onOrder(PurchaseOrderItem::TYPE_MATERIAL);
        $reserved = $this->demand->reservedForProduction();
        $usage = $this->demand->materialUsage($lookback);
        $needs = [];

        Material::query()->where('is_active', true)
            ->where(fn ($q) => $q->where('min_stock', '>', 0)->orWhereIn('id', array_keys(array_filter($reserved))))
            ->orderBy('id')
            ->get(['id', 'code', 'stock', 'min_stock', 'cost'])
            ->each(function (Material $material) use ($onOrder, $reserved, $usage, $cover, $lookback, &$needs) {
                $available = (float) $material->stock + ($onOrder[$material->id] ?? 0) - ($reserved[$material->id] ?? 0);
                $min = (float) $material->min_stock;

                if ($available > $min) {
                    return;
                }

                $forecast = ($usage[$material->id] ?? 0) / max(1, $lookback) * $cover;
                $quantity = MaterialStock::round(max($min - $available, $forecast - $available));

                if ($quantity > 0) {
                    $needs[] = ['type' => PurchaseOrderItem::TYPE_MATERIAL, 'id' => $material->id, 'label' => $material->code, 'quantity' => $quantity, 'price' => (float) $material->cost];
                }
            });

        return $needs;
    }

    /**
     * @param  array<string, array{type: string, id: int, label: string, quantity: float, price: ?float}>  $needs
     * @return array<string, mixed>
     */
    private function draft(array $needs, ?int $warehouseId = null, ?int $leadTimeDays = null): array
    {
        $byType = collect($needs)->groupBy('type');
        $sources = [];
        foreach ($byType as $type => $lines) {
            foreach ($this->demand->suppliers($type, $lines->pluck('id')->all()) as $id => $source) {
                $sources["{$type}:{$id}"] = $source;
            }
        }

        $activeSuppliers = Supplier::query()->where('is_active', true)
            ->whereIn('id', collect($sources)->pluck('supplier_id')->unique())
            ->pluck('id')->flip();
        $costs = Product::query()->whereIn('id', $byType->get(PurchaseOrderItem::TYPE_PRODUCT, collect())->pluck('id'))->pluck('cost', 'id');

        $perSupplier = [];
        $withoutSupplier = [];

        foreach ($needs as $key => $need) {
            $supplierId = $sources[$key]['supplier_id'] ?? null;

            if ($supplierId === null || ! $activeSuppliers->has($supplierId)) {
                $withoutSupplier[] = $need['label'];

                continue;
            }

            $price = $sources[$key]['unit_price'] ?? $need['price'] ?? (float) ($costs[$need['id']] ?? 0);
            $perSupplier[$supplierId][] = [
                'item_type' => $need['type'],
                'material_id' => $need['type'] === PurchaseOrderItem::TYPE_MATERIAL ? $need['id'] : null,
                'product_id' => $need['type'] === PurchaseOrderItem::TYPE_PRODUCT ? $need['id'] : null,
                'quantity' => $need['quantity'],
                'unit_price' => round((float) $price, 2),
                'note' => $need['note'] ?? 'Otomatis: di bawah stok minimum',
            ];
        }

        $codes = [];
        foreach ($perSupplier as $supplierId => $lines) {
            $codes[] = DB::transaction(fn () => $this->saveForSupplier((int) $supplierId, $lines, $warehouseId, $leadTimeDays))->code;
        }

        return [
            'purchase_orders' => $codes,
            'lines' => array_sum(array_map('count', $perSupplier)),
            'without_supplier' => array_slice($withoutSupplier, 0, 50),
            'without_supplier_count' => count($withoutSupplier),
        ];
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function saveForSupplier(int $supplierId, array $lines, ?int $warehouseId = null, ?int $leadTimeDays = null): PurchaseOrder
    {
        $existing = PurchaseOrder::query()
            ->where('origin', self::ORIGIN)->where('status', PurchaseOrder::STATUS_DRAFT)->where('supplier_id', $supplierId)
            ->when($warehouseId === null, fn ($q) => $q->whereNull('warehouse_id'), fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->lockForUpdate()->latest('id')->first();

        if ($existing) {
            // Sambung ke draf otomatis yang belum diperiksa. Baris lama
            // dipertahankan apa adanya (bisa sudah diubah orang).
            $existing->load('items');
            $merged = $existing->items->map(fn (PurchaseOrderItem $item) => [
                'item_type' => $item->item_type,
                'material_id' => $item->material_id,
                'product_id' => $item->product_id,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'note' => $item->note,
            ])->all();

            foreach ($lines as $line) {
                $index = collect($merged)->search(fn (array $old) => $old['item_type'] === $line['item_type']
                    && (int) $old['material_id'] === (int) $line['material_id'] && (int) $old['product_id'] === (int) $line['product_id']);

                if ($index === false) {
                    $merged[] = $line;
                } else {
                    $merged[$index]['quantity'] = MaterialStock::round($merged[$index]['quantity'] + $line['quantity']);
                }
            }

            return $this->purchasing->saveDraft($existing, [], $merged);
        }

        $order = $this->purchasing->saveDraft(null, [
            'supplier_id' => $supplierId,
            'date' => today()->toDateString(),
            'expected_date' => $leadTimeDays === null ? null : today()->addDays($leadTimeDays)->toDateString(),
            'note' => 'Draf otomatis dari Restock Otomatis. Periksa jumlah dan harga, lalu klik Pesan ke Pemasok dan kirim PDF/WhatsApp ke pemasok.',
        ], $lines);
        $order->forceFill(['origin' => self::ORIGIN, 'warehouse_id' => $warehouseId])->save();

        return $order;
    }
}
