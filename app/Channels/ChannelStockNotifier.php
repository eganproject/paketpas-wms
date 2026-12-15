<?php

namespace App\Channels;

use App\Jobs\Channels\PushChannelStock;
use App\Models\ChannelListing;
use App\Models\ProductBundleItem;
use App\Tenancy\TenantContext;

/**
 * Begitu stok barang berubah, antrekan kirim stok (tertunda beberapa detik
 * supaya perubahan beruntun jadi satu kiriman) untuk toko yang menjual
 * barang itu atau paket yang memuatnya. Tidak melakukan apa pun sebelum ada
 * driver marketplace yang terdaftar.
 */
class ChannelStockNotifier
{
    public function __construct(private readonly ChannelRegistry $registry) {}

    /** @param  list<int>  $productIds */
    public function productsChanged(array $productIds): void
    {
        if ($productIds === [] || ! config('channels.sync_enabled')
            || $this->registry->channels() === [] || TenantContext::current()->id() === null) {
            return;
        }

        $bundleIds = ProductBundleItem::query()->whereIn('component_id', $productIds)->pluck('bundle_id')->all();
        $affected = array_values(array_unique([...$productIds, ...$bundleIds]));

        $listings = ChannelListing::query()
            ->whereIn('product_id', $affected)
            ->live()
            ->whereHas('account', fn ($q) => $q->usable()->where('stock_push_enabled', true))
            ->get(['id', 'channel_account_id']);

        $delay = now()->addSeconds((int) config('channels.stock.debounce_seconds', 30));
        $tenantId = TenantContext::current()->require();

        foreach ($listings->groupBy('channel_account_id') as $accountId => $rows) {
            PushChannelStock::dispatch($tenantId, (int) $accountId, 'change', $rows->pluck('id')->sort()->values()->all())
                ->delay($delay);
        }
    }
}
