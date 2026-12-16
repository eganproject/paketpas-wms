<?php

namespace App\Automation;

use App\Models\Bom;
use App\Models\Inbound;
use App\Models\InboundItem;
use App\Models\MaterialMovement;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderMaterial;
use App\Models\ProductionOrderOutput;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Services\RestockReportService;
use App\Support\RestockFilters;
use App\Support\RestockRow;
use Illuminate\Support\Collection;

/**
 * Bahan hitungan bersama restock otomatis dan perencanaan produksi. Semua
 * kueri dikelompokkan (satu kueri per jenis angka), tidak per barang, jadi
 * biayanya tetap kecil walau barangnya ribuan.
 */
class Demand
{
    /** Status PO yang barangnya masih "sedang dipesan". */
    public const OPEN_PO = [PurchaseOrder::STATUS_DRAFT, PurchaseOrder::STATUS_ORDERED, PurchaseOrder::STATUS_PARTIAL];

    /** Status produksi yang hasilnya masih "akan datang". */
    public const OPEN_PRODUCTION = [ProductionOrder::STATUS_DRAFT, ProductionOrder::STATUS_IN_PROGRESS];

    public function __construct(private readonly RestockReportService $restock) {}

    /**
     * Barang jadi aktif (bukan paket) yang saldo bebasnya sudah di/di bawah
     * stok minimum, dengan saran jumlah dari Laporan Restock (kekurangan dari
     * minimum atau perkiraan penjualan selama $coverDays, mana yang lebih besar).
     *
     * @return Collection<int, RestockRow> product_id => baris
     */
    public function thinProducts(int $lookbackDays, int $coverDays): Collection
    {
        $filters = new RestockFilters(
            from: now()->subDays($lookbackDays - 1)->startOfDay(),
            to: now()->endOfDay(),
            coverDays: $coverDays,
            view: 'menipis',
        );

        return $this->restock->lazy($filters)->keyBy('id')->collect();
    }

    /**
     * Jumlah yang masih dalam perjalanan dari PO terbuka (draf ikut dihitung,
     * supaya draf yang belum diperiksa tidak digandakan).
     *
     * @return array<int, float> id barang/bahan => jumlah
     */
    public function onOrder(string $type): array
    {
        $column = $type === PurchaseOrderItem::TYPE_MATERIAL ? 'material_id' : 'product_id';

        return PurchaseOrderItem::query()
            ->join('purchase_orders as po', 'po.id', '=', 'purchase_order_items.purchase_order_id')
            ->whereIn('po.status', self::OPEN_PO)
            ->where('purchase_order_items.item_type', $type)
            ->groupBy("purchase_order_items.{$column}")
            ->selectRaw("purchase_order_items.{$column} as item_id")
            ->selectRaw('SUM(CASE WHEN purchase_order_items.quantity > purchase_order_items.received_quantity
                THEN purchase_order_items.quantity - purchase_order_items.received_quantity ELSE 0 END) as open_quantity')
            ->pluck('open_quantity', 'item_id')
            ->map(fn ($value) => (float) $value)
            ->all();
    }

    /**
     * Hasil produksi yang direncanakan atau sedang dikerjakan.
     *
     * @return array<int, int> product_id => unit
     */
    public function inProduction(): array
    {
        return ProductionOrderOutput::query()
            ->join('production_orders as po', 'po.id', '=', 'production_order_outputs.production_order_id')
            ->whereIn('po.status', self::OPEN_PRODUCTION)
            ->groupBy('production_order_outputs.product_id')
            ->selectRaw('production_order_outputs.product_id as product_id, SUM(production_order_outputs.planned_quantity) as planned')
            ->pluck('planned', 'product_id')
            ->map(fn ($value) => (int) $value)
            ->all();
    }

    /**
     * Bahan yang masih akan diambil oleh produksi terbuka (rencana dikurangi
     * yang sudah dikeluarkan).
     *
     * @return array<int, float> material_id => jumlah
     */
    public function reservedForProduction(): array
    {
        return ProductionOrderMaterial::query()
            ->join('production_orders as po', 'po.id', '=', 'production_order_materials.production_order_id')
            ->whereIn('po.status', self::OPEN_PRODUCTION)
            ->groupBy('production_order_materials.material_id')
            ->selectRaw('production_order_materials.material_id as material_id')
            ->selectRaw('SUM(CASE WHEN production_order_materials.planned_quantity > production_order_materials.issued_quantity
                THEN production_order_materials.planned_quantity - production_order_materials.issued_quantity ELSE 0 END) as reserved')
            ->pluck('reserved', 'material_id')
            ->map(fn ($value) => (float) $value)
            ->all();
    }

    /**
     * Pemakaian bahan oleh produksi selama $days hari terakhir.
     *
     * @return array<int, float> material_id => jumlah
     */
    public function materialUsage(int $days): array
    {
        return MaterialMovement::query()
            ->where('type', 'out')
            ->where('reference_type', ProductionOrder::class)
            ->whereDate('date', '>=', today()->subDays($days - 1)->toDateString())
            ->groupBy('material_id')
            ->selectRaw('material_id, SUM(quantity) as used')
            ->pluck('used', 'material_id')
            ->map(fn ($value) => (float) $value)
            ->all();
    }

    /** @return array<int, true> product_id barang yang punya resep */
    public function productsWithBom(): array
    {
        return Bom::query()->pluck('product_id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    /**
     * Pemasok langganan dan harga terakhir: dari baris PO terakhir (bukan
     * yang batal); bila belum pernah di-PO, dari Barang Masuk terakhir yang
     * mencatat pemasok (harga dari HPP barang).
     *
     * @param  list<int>  $ids
     * @return array<int, array{supplier_id: int, unit_price: ?float}>
     */
    public function suppliers(string $type, array $ids): array
    {
        $column = $type === PurchaseOrderItem::TYPE_MATERIAL ? 'material_id' : 'product_id';
        $found = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            PurchaseOrderItem::query()
                ->join('purchase_orders as po', 'po.id', '=', 'purchase_order_items.purchase_order_id')
                ->where('po.status', '!=', PurchaseOrder::STATUS_CANCELLED)
                ->where('purchase_order_items.item_type', $type)
                ->whereIn("purchase_order_items.{$column}", $chunk)
                ->orderByDesc('po.date')->orderByDesc('po.id')
                ->get(["purchase_order_items.{$column} as item_id", 'po.supplier_id', 'purchase_order_items.unit_price'])
                ->each(function ($row) use (&$found) {
                    $found[(int) $row->item_id] ??= ['supplier_id' => (int) $row->supplier_id, 'unit_price' => (float) $row->unit_price];
                });
        }

        if ($type === PurchaseOrderItem::TYPE_MATERIAL) {
            return $found;
        }

        $missing = array_values(array_diff($ids, array_keys($found)));

        foreach (array_chunk($missing, 500) as $chunk) {
            InboundItem::query()
                ->join('inbounds as i', 'i.id', '=', 'inbound_items.inbound_id')
                ->where('i.status', Inbound::STATUS_POSTED)
                ->whereNotNull('i.supplier_id')
                ->whereIn('inbound_items.product_id', $chunk)
                ->orderByDesc('i.date')->orderByDesc('i.id')
                ->get(['inbound_items.product_id as item_id', 'i.supplier_id'])
                ->each(function ($row) use (&$found) {
                    $found[(int) $row->item_id] ??= ['supplier_id' => (int) $row->supplier_id, 'unit_price' => null];
                });
        }

        return $found;
    }
}
