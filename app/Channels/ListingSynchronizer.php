<?php

namespace App\Channels;

use App\Channels\Data\ListingData;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\Product;
use Carbon\CarbonInterface;

/**
 * Menyimpan produk/varian marketplace dan mencocokkan SKU-nya ke SKU
 * internal. Pasangan yang dibuat manual tidak pernah ditimpa otomatis.
 */
class ListingSynchronizer
{
    /** @param  list<ListingData>  $listings */
    public function upsert(ChannelAccount $account, array $listings, CarbonInterface $seenAt): int
    {
        if ($listings === []) {
            return 0;
        }

        $skus = collect($listings)->pluck('externalSku')->filter()->unique()->values();
        $products = $skus->isEmpty() ? collect() : Product::query()->whereIn('sku', $skus)->pluck('id', 'sku');

        foreach ($listings as $data) {
            $listing = ChannelListing::query()->firstOrNew([
                'channel_account_id' => $account->id,
                'external_product_id' => $data->externalProductId,
                'external_variant_id' => $data->externalVariantId,
            ]);

            $listing->fill([
                'external_sku' => $data->externalSku,
                'title' => $data->title,
                'variant_name' => $data->variantName,
                'channel_price' => $data->price,
                'channel_stock' => $data->stock,
                'channel_status' => $data->status,
                'image_url' => $data->imageUrl,
                'last_seen_at' => $seenAt,
                'removed_at' => null,
            ]);

            if ($listing->match_type !== ChannelListing::MATCH_MANUAL) {
                $productId = $data->externalSku ? $products->get($data->externalSku) : null;
                $listing->product_id = $productId;
                $listing->match_type = $productId === null ? null : ChannelListing::MATCH_AUTO;
            }

            $listing->save();
        }

        return count($listings);
    }

    /** Listing yang tidak terlihat lagi di tarikan lengkap ditandai terhapus. */
    public function markMissingAsRemoved(ChannelAccount $account, CarbonInterface $seenAt): int
    {
        return ChannelListing::query()
            ->where('channel_account_id', $account->id)
            ->whereNull('removed_at')
            ->where(fn ($q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', $seenAt))
            ->update(['removed_at' => now()]);
    }

    /**
     * Cocokkan ulang listing yang tidak dipasangkan manual dengan SKU
     * internal (mis. setelah barang baru didaftarkan). Tanpa memanggil
     * marketplace. Mengembalikan jumlah listing yang pasangannya berubah.
     */
    public function autoMatch(?ChannelAccount $account = null): int
    {
        $changed = 0;

        ChannelListing::query()
            ->when($account, fn ($q) => $q->where('channel_account_id', $account->id))
            ->where(fn ($q) => $q->whereNull('match_type')->orWhere('match_type', '!=', ChannelListing::MATCH_MANUAL))
            ->whereNull('removed_at')
            ->chunkById(500, function ($listings) use (&$changed) {
                $products = Product::query()
                    ->whereIn('sku', $listings->pluck('external_sku')->filter()->unique()->values())
                    ->pluck('id', 'sku');

                foreach ($listings as $listing) {
                    $productId = $listing->external_sku ? $products->get($listing->external_sku) : null;

                    if ($listing->product_id === $productId) {
                        continue;
                    }

                    $listing->forceFill([
                        'product_id' => $productId,
                        'match_type' => $productId === null ? null : ChannelListing::MATCH_AUTO,
                        'stock_pushed' => null,
                    ])->save();
                    $changed++;
                }
            });

        return $changed;
    }

    /** Lepas pasangan manual: listing kembali dicocokkan otomatis lewat SKU. */
    public function resetToAuto(ChannelListing $listing): ChannelListing
    {
        $productId = $listing->external_sku
            ? Product::query()->where('sku', $listing->external_sku)->value('id')
            : null;

        $listing->forceFill([
            'product_id' => $productId,
            'match_type' => $productId === null ? null : ChannelListing::MATCH_AUTO,
            'stock_pushed' => null,
        ])->save();

        return $listing;
    }

    /** Pasangkan manual (dari layar pemetaan SKU). */
    public function mapManually(ChannelListing $listing, ?Product $product): ChannelListing
    {
        $listing->forceFill([
            'product_id' => $product?->id,
            'match_type' => $product ? ChannelListing::MATCH_MANUAL : null,
            'stock_pushed' => null,
        ])->save();

        return $listing;
    }
}
