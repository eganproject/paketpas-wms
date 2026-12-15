<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelOrder;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\ProductBundleItem;
use App\Tenancy\TenantDB;
use Illuminate\Support\Collection;

/**
 * Berapa yang boleh dijanjikan di marketplace untuk tiap listing.
 *
 *   barang biasa = saldo rak − unit di dokumen keluar yang belum diproses
 *                  − unit pesanan toko terbuka yang belum punya dokumen
 *                    kirim (lihat reservedUnits: tiap pesanan dihitung
 *                    tepat sekali di tahapnya)
 *   lalu dibagi per toko bila ada jatah alokasi (StockAllocator)
 *   paket        = jumlah paket utuh yang bisa dibentuk dari sisa komponennya
 *                  (jatah komponen di toko itu)
 *   lalu dikurangi penyangga toko (settings.stock_buffer), tidak pernah < 0.
 *
 * Barang/paket nonaktif selalu 0.
 */
class ChannelStockCalculator
{
    public function __construct(private readonly StockAllocator $allocator) {}

    /**
     * @param  Collection<int, ChannelListing>  $listings  milik satu toko
     * @return array<int, int> listing_id => jumlah
     */
    public function forListings(ChannelAccount $account, Collection $listings): array
    {
        $productIds = $listings->pluck('product_id')->filter()->unique()->values();

        if ($productIds->isEmpty()) {
            return [];
        }

        $products = Product::query()->whereKey($productIds)->get()->keyBy('id');
        $recipes = ProductBundleItem::query()
            ->whereIn('bundle_id', $products->filter->isBundle()->keys())
            ->get()
            ->groupBy('bundle_id');

        $singleIds = $products->reject->isBundle()->keys()
            ->merge($recipes->flatten(1)->pluck('component_id'))
            ->unique()->values();

        $free = $this->available($singleIds);

        // Jatah per toko (bila diatur). Paket dihitung dari jatah komponennya.
        $free = collect($this->allocator->forAccount($account, $free->all()));

        $buffer = max(0, (int) $account->setting('stock_buffer', 0));
        $result = [];

        foreach ($listings as $listing) {
            $product = $products->get($listing->product_id);

            if ($product === null) {
                continue;
            }

            $qty = $product->isBundle()
                ? $this->bundleSets($product, $recipes->get($product->id, collect()), $free)
                : (int) ($free[$product->id] ?? 0);

            $result[$listing->id] = max(0, $qty - $buffer);
        }

        return $result;
    }

    /**
     * Stok tersedia barang biasa sebelum dibagi ke toko.
     *
     * @param  Collection<int, int>  $singleIds
     * @return Collection<int, int> product_id => unit
     */
    public function available(Collection $singleIds): Collection
    {
        $singles = Product::query()->whereKey($singleIds)->get()->keyBy('id');
        $committed = Product::committedUnits($singleIds);
        $reserved = $this->reservedUnits($singleIds);

        return $singles->map(fn (Product $p) => $p->is_active
            ? max(0, (int) $p->stock - ($committed[$p->id] ?? 0) - ($reserved[$p->id] ?? 0))
            : 0);
    }

    /**
     * Pratinjau: berapa unit satu barang/paket yang akan ditawarkan tiap toko
     * peserta alokasi (sebelum penyangga).
     *
     * @return array{available: int, shares: array<int, int>}
     */
    public function preview(Product $product): array
    {
        $recipe = $product->isBundle()
            ? ProductBundleItem::query()->where('bundle_id', $product->id)->get()
            : collect();
        $ids = $product->isBundle() ? $recipe->pluck('component_id')->unique()->values() : collect([$product->id]);
        $free = $this->available($ids);
        $shares = [];

        foreach ($this->allocator->participants() as $account) {
            $mine = collect($this->allocator->forAccount($account, $free->all()));
            $shares[$account->id] = $product->isBundle()
                ? $this->bundleSets($product, $recipe, $mine)
                : (int) ($mine[$product->id] ?? 0);
        }

        return [
            'available' => $product->isBundle() ? $this->bundleSets($product, $recipe, $free) : (int) ($free[$product->id] ?? 0),
            'shares' => $shares,
        ];
    }

    private function bundleSets(Product $bundle, Collection $recipe, Collection $free): int
    {
        if (! $bundle->is_active || $recipe->isEmpty()) {
            return 0;
        }

        return (int) $recipe->min(fn (ProductBundleItem $line) => $line->quantity < 1
            ? 0
            : intdiv((int) ($free[$line->component_id] ?? 0), $line->quantity));
    }

    /**
     * Unit barang biasa yang ditahan pesanan toko, dihitung tepat sekali
     * per pesanan menurut tahapnya (docs/FULFILLMENT.md):
     *
     *  1. pesanan toko belum bayar / perlu dikirim yang belum jadi pesanan
     *     gudang (belum ada resi atau SKU belum dipetakan): dari barang
     *     pesanan toko;
     *  2. sudah jadi pesanan gudang tetapi dokumen kirimnya belum dibuat
     *     (atau ditolak): dari barang pesanan gudang;
     *  3. dokumen kirim draf/menunggu: sudah dihitung committedUnits, di sini 0;
     *  4. dokumen kirim diproses: stok rak sudah berkurang, di sini 0;
     *  5. batal (di marketplace atau di gudang): 0.
     *
     * Pesanan paket dipecah ke komponennya.
     *
     * @return array<int, int>
     */
    private function reservedUnits(Collection $singleIds): array
    {
        $tenant = TenantDB::id();

        $waiting = TenantDB::table('channel_order_items as coi')
            ->join('channel_orders as co', 'co.id', '=', 'coi.channel_order_id')
            ->where('co.tenant_id', $tenant)
            ->whereIn('co.status', ChannelOrder::RESERVING_STATUSES)
            ->whereNull('co.shipment_order_id')
            ->whereNotNull('coi.product_id')
            ->groupBy('coi.product_id')
            ->selectRaw('coi.product_id, SUM(coi.quantity) as qty')
            ->get();

        $inWarehouse = TenantDB::table('shipment_order_items as soi')
            ->join('shipment_orders as so', 'so.id', '=', 'soi.shipment_order_id')
            ->join('channel_orders as co', 'co.shipment_order_id', '=', 'so.id')
            ->where('co.tenant_id', $tenant)
            ->where('so.tenant_id', $tenant)
            ->whereIn('co.status', [ChannelOrder::STATUS_TO_SHIP, ChannelOrder::STATUS_SHIPPED])
            ->whereNull('so.cancelled_at')
            ->whereNotNull('soi.product_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('outbounds as o')
                ->whereColumn('o.shipment_order_id', 'so.id')
                ->whereIn('o.status', [Outbound::STATUS_DRAFT, Outbound::STATUS_PENDING, Outbound::STATUS_POSTED]))
            ->groupBy('soi.product_id')
            ->selectRaw('soi.product_id, SUM(soi.quantity) as qty')
            ->get();

        $rows = $waiting->concat($inWarehouse);

        if ($rows->isEmpty()) {
            return [];
        }

        $recipes = ProductBundleItem::query()
            ->whereIn('bundle_id', $rows->pluck('product_id')->unique()->values())
            ->get()
            ->groupBy('bundle_id');

        $reserved = [];

        foreach ($rows as $row) {
            $lines = $recipes->get($row->product_id);
            $parts = $lines
                ? $lines->map(fn (ProductBundleItem $l) => [(int) $l->component_id, (int) $row->qty * (int) $l->quantity])
                : collect([[(int) $row->product_id, (int) $row->qty]]);

            foreach ($parts as [$id, $qty]) {
                $reserved[$id] = ($reserved[$id] ?? 0) + $qty;
            }
        }

        return array_intersect_key($reserved, array_flip($singleIds->all()));
    }
}
