<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelOrder;
use App\Models\Product;
use App\Models\ProductBundleItem;
use App\Tenancy\TenantDB;
use Illuminate\Support\Collection;

/**
 * Berapa yang boleh dijanjikan di marketplace untuk tiap listing.
 *
 *   barang biasa = saldo rak − unit di dokumen keluar yang belum diproses
 *                  − unit pesanan marketplace terbuka yang belum punya
 *                    dokumen gudang (belum bayar / siap kirim)
 *   paket        = jumlah paket utuh yang bisa dibentuk dari sisa komponennya
 *   lalu dikurangi penyangga toko (settings.stock_buffer), tidak pernah < 0.
 *
 * Barang/paket nonaktif selalu 0.
 */
class ChannelStockCalculator
{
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

        $singles = Product::query()->whereKey($singleIds)->get()->keyBy('id');
        $committed = Product::committedUnits($singleIds);
        $reserved = $this->reservedUnits($singleIds);

        $free = $singles->map(fn (Product $p) => $p->is_active
            ? max(0, (int) $p->stock - ($committed[$p->id] ?? 0) - ($reserved[$p->id] ?? 0))
            : 0);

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
     * Unit barang biasa yang dipegang pesanan marketplace terbuka tanpa
     * dokumen gudang. Pesanan paket dipecah ke komponennya.
     *
     * @return array<int, int>
     */
    private function reservedUnits(Collection $singleIds): array
    {
        $rows = TenantDB::table('channel_order_items as coi')
            ->join('channel_orders as co', 'co.id', '=', 'coi.channel_order_id')
            ->where('co.tenant_id', TenantDB::id())
            ->whereIn('co.status', ChannelOrder::RESERVING_STATUSES)
            ->whereNull('co.shipment_order_id')
            ->whereNotNull('coi.product_id')
            ->groupBy('coi.product_id')
            ->selectRaw('coi.product_id, SUM(coi.quantity) as qty')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $recipes = ProductBundleItem::query()
            ->whereIn('bundle_id', $rows->pluck('product_id'))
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
