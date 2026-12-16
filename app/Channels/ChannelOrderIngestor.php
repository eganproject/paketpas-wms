<?php

namespace App\Channels;

use App\Channels\Data\ChannelOrderData;
use App\Channels\Data\ChannelOrderItemData;
use App\Channels\Pricing\ChannelPriceCalculator;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelOrder;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

/**
 * Menyimpan pesanan marketplace (dari polling maupun webhook) secara
 * idempoten: pesanan yang sama ditulis ulang, bukan digandakan, dan
 * pembaruan yang lebih lama dari yang tersimpan diabaikan (webhook dan
 * polling bisa datang tidak berurutan).
 */
class ChannelOrderIngestor
{
    /** @var array<int, true> barang yang stok tersedianya mungkin berubah */
    private array $touched = [];

    public function __construct(
        private readonly ChannelPriceCalculator $costs,
        private readonly ChannelOrderFulfillment $fulfillment,
    ) {}

    /**
     * Barang yang tersentuh sejak panggilan terakhir. Pemanggil (tarik
     * pesanan, webhook) meneruskannya sekali ke ChannelStockNotifier supaya
     * toko lain yang menjual barang yang sama ikut diperbarui.
     *
     * @return list<int>
     */
    public function takeTouchedProducts(): array
    {
        $ids = array_keys($this->touched);
        $this->touched = [];

        return $ids;
    }

    public function ingest(ChannelAccount $account, ChannelOrderData $data): ChannelOrder
    {
        return DB::transaction(function () use ($account, $data) {
            $order = ChannelOrder::query()
                ->where('channel_account_id', $account->id)
                ->where('external_order_id', $data->externalOrderId)
                ->lockForUpdate()
                ->first();

            if ($order && $data->updatedAt && $order->external_updated_at
                && $data->updatedAt->lt($order->external_updated_at)) {
                return $order;
            }

            $order ??= new ChannelOrder([
                'channel_account_id' => $account->id,
                'external_order_id' => $data->externalOrderId,
            ]);

            // Status yang belum dikenal tidak boleh membuat pesanan menahan
            // stok selamanya (dulu dianggap "belum dibayar"). Pesanan yang
            // sudah ada tetap pada status terakhirnya sampai marketplace
            // mengirim status yang dikenal.
            $unknown = $data->status === ChannelOrder::STATUS_UNKNOWN;

            $order->fill([
                'status' => $unknown && $order->exists ? $order->status : $data->status,
                'external_status' => $data->externalStatus,
                'buyer_name' => $data->buyerName,
                'currency' => $data->currency,
                'subtotal_amount' => $data->subtotalAmount,
                'shipping_fee' => $data->shippingFee,
                'total_amount' => $data->totalAmount,
                // Tarikan daftar pesanan tidak selalu membawa resi/kurir:
                // nilai yang sudah ada jangan dihapus.
                'courier' => $data->courier ?? $order->courier,
                'tracking_number' => $data->trackingNumber ?? $order->tracking_number,
                'ordered_at' => $data->orderedAt,
                'paid_at' => $data->paidAt,
                'ship_by_at' => $data->shipByAt,
                'external_updated_at' => $data->updatedAt,
                'sync_error' => null,
                'synced_at' => now(),
            ])->save();

            $before = $order->wasRecentlyCreated ? [] : $order->items()->pluck('product_id')->filter()->all();

            if ($data->items !== []) {
                $this->replaceItems($account, $order, $data->items);
                $order->unsetRelation('items');
            }

            if (filled($data->notice)) {
                $order->forceFill(['sync_error' => mb_substr(trim($data->notice.' '.$order->sync_error), 0, 500)])->save();
            }

            if ($unknown) {
                $order->forceFill(['sync_error' => mb_substr(trim('Status marketplace "'.$data->externalStatus.'" belum dikenal Paketpas. '.$order->sync_error), 0, 500)])->save();
            }

            // Pesanan gudang (QC Kemas -> Serah Terima) dibuat/diperbarui di
            // transaksi yang sama, jadi pesanan toko dan pesanan gudang tidak
            // pernah berbeda status di tengah jalan.
            $order->setRelation('account', $account);

            foreach ([...$before, ...$this->fulfillment->sync($order)] as $id) {
                $this->touched[(int) $id] = true;
            }

            return $order;
        });
    }

    /** @param  list<ChannelOrderItemData>  $items */
    private function replaceItems(ChannelAccount $account, ChannelOrder $order, array $items): void
    {
        // HPP yang sudah tercatat dipertahankan: pembaruan status pesanan
        // tidak boleh mengubah laba hanya karena HPP master berubah.
        $previousCosts = $order->items()->whereNotNull('unit_cost')->pluck('unit_cost', 'product_id');
        $order->items()->delete();

        $listings = ChannelListing::query()
            ->where('channel_account_id', $account->id)
            ->where(function ($q) use ($items) {
                foreach ($items as $item) {
                    if ($item->externalProductId !== null) {
                        $q->orWhere(fn ($w) => $w->where('external_product_id', $item->externalProductId)
                            ->where('external_variant_id', $item->externalVariantId));
                    }
                }
            })
            ->get()
            ->keyBy(fn (ChannelListing $l) => $l->external_product_id.'|'.$l->external_variant_id);

        // Cadangan: SKU marketplace yang persis sama dengan SKU internal.
        $skus = collect($items)->pluck('externalSku')->filter()->unique()->values();
        $bySku = $skus->isEmpty() ? collect() : Product::query()->whereIn('sku', $skus)->pluck('id', 'sku');

        $products = Product::query()
            ->with('bundleComponents.component:id,cost')
            ->whereKey(collect($listings)->pluck('product_id')->merge($bySku->values())->filter()->unique()->values())
            ->get()
            ->keyBy('id');
        $unmapped = [];

        foreach ($items as $item) {
            $listing = $item->externalProductId === null
                ? null
                : $listings->get($item->externalProductId.'|'.$item->externalVariantId);
            $productId = $listing?->product_id ?? ($item->externalSku ? $bySku->get($item->externalSku) : null);

            if ($productId === null) {
                $unmapped[] = $item->externalSku ?: ($item->name ?? '?');
            }

            $order->items()->create([
                'channel_listing_id' => $listing?->id,
                'external_item_id' => $item->externalItemId,
                'external_product_id' => $item->externalProductId,
                'external_variant_id' => $item->externalVariantId,
                'external_sku' => $item->externalSku,
                'name' => $item->name,
                'quantity' => max(0, $item->quantity),
                'unit_price' => $item->unitPrice,
                'discount_amount' => $item->discountAmount,
                'product_id' => $productId,
                'unit_cost' => $productId === null ? null : ($previousCosts[$productId]
                    ?? ($products->has($productId) ? $this->costs->cost($products[$productId]) : null)),
            ]);
        }

        if ($unmapped !== []) {
            $order->forceFill(['sync_error' => mb_substr('SKU belum dipetakan: '.implode(', ', array_unique($unmapped)), 0, 500)])->save();
        }
    }
}
