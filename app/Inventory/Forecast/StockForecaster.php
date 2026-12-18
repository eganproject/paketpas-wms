<?php

namespace App\Inventory\Forecast;

use App\Automation\Demand;
use App\Billing\ModuleAccess;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantDB;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Prediksi stok per barang (total atau satu gudang): kecepatan jual, kapan
 * habis, kapan paling lambat memesan, berapa yang dipesan, dan stok mati.
 *
 * Semua angka diambil dengan kueri berkelompok (satu kueri per jenis
 * angka), lalu digabung di PHP. Ribuan barang tetap enam kueri.
 *
 * Penjualan = barang keluar lewat dokumen barang keluar (saldo layak jual),
 * sama seperti Laporan Restock: selisih opname, penyesuaian, pindah stok,
 * atau barang rusak bukan permintaan pembeli. Paket bundling tidak ikut:
 * yang dipesan adalah barang isinya, dan penjualan paket sudah tercatat
 * sebagai barang keluar isinya.
 */
class StockForecaster
{
    public function __construct(private readonly ModuleAccess $modules) {}

    /**
     * @return Collection<int, ForecastRow> product_id => baris
     */
    public function rows(
        ?ForecastSettings $settings = null,
        ?int $warehouseId = null,
        ?string $search = null,
        ?string $category = null,
        bool $activeOnly = false,
        ?array $productIds = null,
    ): Collection {
        $settings ??= ForecastSettings::current();
        $today = now()->startOfDay();
        $defaultWarehouse = $warehouseId === null ? null : Warehouse::defaultId();

        $products = $this->products($warehouseId, $search, $category, $activeOnly, $productIds);

        if ($products->isEmpty()) {
            return collect();
        }

        $sales = $this->sales($settings, $today, $warehouseId, $defaultWarehouse);
        $lastSold = $this->lastSold($warehouseId, $defaultWarehouse);
        $committed = $this->committed($warehouseId, $defaultWarehouse);
        $onOrder = $this->onOrder($warehouseId, $defaultWarehouse);
        $inProduction = $this->inProduction($warehouseId, $defaultWarehouse);

        return $products->mapWithKeys(function (object $p) use ($warehouseId, $settings, $today, $sales, $lastSold, $committed, $onOrder, $inProduction) {
            $id = (int) $p->id;

            return [$id => new ForecastRow(
                id: $id,
                sku: (string) $p->sku,
                name: (string) $p->name,
                category: $p->category ?: null,
                unit: (string) ($p->unit ?: 'pcs'),
                active: (bool) $p->is_active,
                stock: (int) $p->stock,
                // Stok minimum diatur untuk total semua gudang: per gudang
                // hanya laju jual yang dipakai.
                minStock: $warehouseId === null ? (int) $p->min_stock : 0,
                cost: $p->cost === null ? null : (float) $p->cost,
                sold: (int) ($sales[$id]->sold ?? 0),
                soldRecent: (int) ($sales[$id]->recent ?? 0),
                committed: (int) ($committed[$id] ?? 0),
                onOrder: (int) ceil((float) ($onOrder[$id] ?? 0)),
                inProduction: (int) ($inProduction[$id] ?? 0),
                lastSoldAt: isset($lastSold[$id]) ? Carbon::parse($lastSold[$id]) : null,
                createdAt: $p->created_at ? Carbon::parse($p->created_at) : null,
                settings: $settings,
                today: $today,
            )];
        });
    }

    /** @return Collection<int, object> */
    private function products(?int $warehouseId, ?string $search, ?string $category, bool $activeOnly, ?array $productIds): Collection
    {
        $query = TenantDB::table('products as p')
            ->where('p.type', Product::TYPE_SINGLE)
            ->when($activeOnly, fn (Builder $q) => $q->where('p.is_active', true))
            ->when($productIds !== null, fn (Builder $q) => $q->whereIn('p.id', $productIds))
            ->when($search, fn (Builder $q, string $term) => $q->where(fn (Builder $q) => $q
                ->whereLike('p.sku', "%{$term}%")
                ->orWhereLike('p.name', "%{$term}%")
                ->orWhereLike('p.barcode', "%{$term}%")))
            ->when($category, fn (Builder $q, string $c) => $q->where('p.category', $c))
            ->select('p.id', 'p.sku', 'p.name', 'p.category', 'p.unit', 'p.is_active', 'p.min_stock', 'p.cost', 'p.created_at');

        if ($warehouseId === null) {
            $query->addSelect('p.stock');
        } else {
            $query->leftJoin('warehouse_stocks as ws', fn ($join) => $join->on('ws.product_id', '=', 'p.id')->where('ws.warehouse_id', $warehouseId))
                ->selectRaw('COALESCE(ws.stock, 0) as stock');
        }

        return $query->orderBy('p.id')->get();
    }

    /** Kolom gudang dokumen; baris lama tanpa gudang = gudang default. */
    private function whereWarehouse(Builder $query, string $column, ?int $warehouseId, ?int $defaultWarehouse): Builder
    {
        if ($warehouseId === null) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q->where($column, $warehouseId)
            ->when($warehouseId === $defaultWarehouse, fn (Builder $q) => $q->orWhereNull($column)));
    }

    /** @return Collection<int, object{sold: int, recent: int}> */
    private function sales(ForecastSettings $settings, Carbon $today, ?int $warehouseId, ?int $defaultWarehouse): Collection
    {
        $from = $today->copy()->subDays($settings->lookbackDays - 1);
        $recentFrom = $today->copy()->subDays(6);

        $query = TenantDB::table('stock_movements')
            ->select('product_id')
            // Paket batal sesudah serah terima mengembalikan stok atas dokumen
            // barang keluar yang sama: itu bukan permintaan, jadi dikurangkan.
            ->selectRaw("SUM(CASE WHEN type = 'out' THEN quantity ELSE -quantity END) as sold")
            ->selectRaw("SUM(CASE WHEN created_at >= ? THEN (CASE WHEN type = 'out' THEN quantity ELSE -quantity END) ELSE 0 END) as recent", [$recentFrom])
            ->where('bucket', StockMovement::BUCKET_GOOD)
            ->where('reference_type', Outbound::class)
            ->where('created_at', '>=', $from)
            ->groupBy('product_id');

        return $this->whereWarehouse($query, 'warehouse_id', $warehouseId, $defaultWarehouse)
            ->get()->keyBy('product_id');
    }

    /** @return array<int, string> tanggal terakhir terjual */
    private function lastSold(?int $warehouseId, ?int $defaultWarehouse): array
    {
        $query = TenantDB::table('stock_movements')
            ->where('bucket', StockMovement::BUCKET_GOOD)
            ->where('reference_type', Outbound::class)
            ->where('type', 'out')
            ->groupBy('product_id')
            ->selectRaw('product_id, MAX(created_at) as last_at');

        return $this->whereWarehouse($query, 'warehouse_id', $warehouseId, $defaultWarehouse)
            ->pluck('last_at', 'product_id')->all();
    }

    /** @return array<int, int> */
    private function committed(?int $warehouseId, ?int $defaultWarehouse): array
    {
        $query = Outbound::committedLines()
            ->select('oi.product_id')
            ->selectRaw('SUM(oi.quantity) as committed')
            ->groupBy('oi.product_id');

        return $this->whereWarehouse($query, 'o.warehouse_id', $warehouseId, $defaultWarehouse)
            ->pluck('committed', 'product_id')->map(fn ($v) => (int) $v)->all();
    }

    /** Sisa yang belum diterima dari PO terbuka (draf ikut, supaya tidak dipesan dua kali). */
    private function onOrder(?int $warehouseId, ?int $defaultWarehouse): array
    {
        if (! $this->modules->enabled(TenantContext::current()->id(), ModuleAccess::PURCHASING)) {
            return [];
        }

        $query = TenantDB::table('purchase_order_items as poi')
            ->join('purchase_orders as po', 'po.id', '=', 'poi.purchase_order_id')
            ->whereIn('po.status', Demand::OPEN_PO)
            ->where('poi.item_type', 'product')
            ->whereNotNull('poi.product_id')
            ->groupBy('poi.product_id')
            ->selectRaw('poi.product_id as product_id')
            ->selectRaw('SUM(CASE WHEN poi.quantity > poi.received_quantity THEN poi.quantity - poi.received_quantity ELSE 0 END) as open_quantity');

        return $this->whereWarehouse($query, 'po.warehouse_id', $warehouseId, $defaultWarehouse)
            ->pluck('open_quantity', 'product_id')->map(fn ($v) => (float) $v)->all();
    }

    /** Hasil produksi yang direncanakan atau sedang dikerjakan (belum masuk stok). */
    private function inProduction(?int $warehouseId, ?int $defaultWarehouse): array
    {
        if (! $this->modules->enabled(TenantContext::current()->id(), ModuleAccess::PRODUCTION)) {
            return [];
        }

        $query = TenantDB::table('production_order_outputs as pout')
            ->join('production_orders as po', 'po.id', '=', 'pout.production_order_id')
            ->whereIn('po.status', Demand::OPEN_PRODUCTION)
            ->groupBy('pout.product_id')
            ->selectRaw('pout.product_id as product_id, SUM(pout.planned_quantity) as planned');

        return $this->whereWarehouse($query, 'po.warehouse_id', $warehouseId, $defaultWarehouse)
            ->pluck('planned', 'product_id')->map(fn ($v) => (int) $v)->all();
    }
}
