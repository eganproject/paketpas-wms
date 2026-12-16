<?php

namespace App\Channels;

use App\Channels\Pricing\ChannelPriceCalculator;
use App\Models\ChannelListing;
use App\Models\ChannelOrder;
use App\Models\ChannelOrderItem;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\ShipmentOrder;
use App\Services\OrderPlanner;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Menjadikan pesanan toko (Shopee/TikTok lewat API) pesanan gudang, supaya
 * QC Kemas dan Serah Terima bekerja langsung darinya tanpa Import Resi.
 * Desain lengkap di docs/FULFILLMENT.md.
 *
 * Aturan pokok:
 *  - Pesanan gudang dibuat sekali per pesanan toko, hanya bila statusnya
 *    "perlu dikirim", resinya sudah terbit, dan semua barangnya sudah
 *    dipetakan ke SKU internal. Tautan disimpan di
 *    channel_orders.shipment_order_id (unik), jadi webhook ulang maupun
 *    polling tidak pernah membuat pesanan gudang kedua.
 *  - Resi yang sudah ada dari Import Resi lama ditautkan, bukan digandakan.
 *  - Batal di marketplace = pesanan gudang ditandai batal oleh sistem, dan
 *    pengajuan kirim yang masih antre ditarik. Stok yang ditahan ikut lepas.
 *  - Isi dan resi hanya diperbarui selama gudang belum membuat dokumennya.
 *
 * Dipanggil di dalam transaksi ChannelOrderIngestor (baris pesanan toko
 * sudah dikunci), atau sendiri lewat retryWaiting().
 */
class ChannelOrderFulfillment
{
    public function __construct(private readonly ChannelPriceCalculator $costs) {}

    /**
     * Selaraskan pesanan gudang dengan pesanan toko.
     *
     * @return list<int> barang yang stok tersedianya mungkin berubah
     */
    public function sync(ChannelOrder $order): array
    {
        $order->loadMissing(['account', 'items']);
        $touched = $order->items->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->all();

        $shipment = $order->shipment_order_id
            ? ShipmentOrder::query()->whereKey($order->shipment_order_id)->lockForUpdate()->first()
            : null;

        if ($shipment === null) {
            if ($order->shipment_order_id !== null) {
                // Pesanan gudangnya dihapus orang: jangan dibuat ulang diam-diam.
                return $touched;
            }

            $shipment = $this->promote($order);

            if ($shipment === null) {
                return $touched;
            }
        } else {
            $touched = [...$touched, ...$shipment->items()->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->all()];
            $this->refresh($order, $shipment);
        }

        $this->syncCancellation($order, $shipment);

        return array_values(array_unique($touched));
    }

    /**
     * Pesanan toko yang menunggu (resi belum terbit / SKU belum dipetakan)
     * dicoba lagi tanpa memanggil marketplace. Dipanggil setelah pemetaan
     * SKU berubah dan setiap tarikan pesanan.
     *
     * @return list<int> barang yang terdampak
     */
    public function retryWaiting(?int $accountId = null): array
    {
        $touched = [];

        // Semua yang menunggu diperiksa, sedikit demi sedikit. Dulu dibatasi
        // 500 terlama, sehingga pesanan lama yang SKU-nya tak kunjung
        // dipetakan menghalangi pesanan baru di belakangnya.
        ChannelOrder::query()
            ->whereIn('status', [ChannelOrder::STATUS_TO_SHIP, ChannelOrder::STATUS_SHIPPED])
            ->whereNull('shipment_order_id')
            ->whereNotNull('tracking_number')
            ->when($accountId, fn ($q) => $q->where('channel_account_id', $accountId))
            ->select('id')
            ->chunkById(200, function ($chunk) use (&$touched) {
                foreach ($chunk->pluck('id') as $id) {
                    DB::transaction(function () use ($id, &$touched) {
                        $order = ChannelOrder::query()->whereKey($id)->lockForUpdate()->first();

                        if ($order === null || $order->shipment_order_id !== null) {
                            return;
                        }

                        if ($this->remapItems($order) > 0) {
                            $order->unsetRelation('items');
                        }

                        $touched = [...$touched, ...$this->sync($order)];
                    });
                }
            });

        return array_values(array_unique($touched));
    }

    /**
     * Pesanan toko yang sudah siap dijadikan pesanan gudang.
     *
     * Biasanya berstatus "perlu dikirim". Pesanan yang sudah keburu
     * "dikirim" di marketplace sebelum Paketpas sempat melihat resinya
     * (sinkron terlambat, atur kirim di Seller Center) tetap dijadikan
     * pesanan gudang supaya stoknya tertahan dan gudang memprosesnya,
     * asalkan dibayar setelah toko dihubungkan ke Paketpas. Pesanan dari
     * sebelum itu sudah diurus di luar Paketpas.
     */
    public function promotable(ChannelOrder $order): bool
    {
        return $this->promotableStatus($order)
            && filled($order->tracking_number)
            && ! ShipmentOrder::looksCancelled($order->external_status)
            && $order->items->isNotEmpty()
            && $order->items->every(fn (ChannelOrderItem $item) => $item->product_id !== null)
            && $order->items->sum('quantity') > 0;
    }

    private function promotableStatus(ChannelOrder $order): bool
    {
        if ($order->status === ChannelOrder::STATUS_TO_SHIP) {
            return true;
        }

        if ($order->status !== ChannelOrder::STATUS_SHIPPED) {
            return false;
        }

        $since = $order->account?->created_at;
        $placed = $order->paid_at ?? $order->ordered_at;

        return $since !== null && $placed !== null && $placed->gte($since);
    }

    private function promote(ChannelOrder $order): ?ShipmentOrder
    {
        if (! $this->promotable($order)) {
            return null;
        }

        $existing = ShipmentOrder::query()
            ->where('tracking_number', $order->tracking_number)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            $owner = ChannelOrder::query()->where('shipment_order_id', $existing->id)->value('external_order_id');

            if ($owner !== null) {
                $this->note($order, "Resi {$order->tracking_number} sudah dipakai pesanan {$owner}.");

                return null;
            }

            // Resi yang sama dari Import Resi lama: ditautkan saja. Isi dan
            // tahapannya tetap milik gudang; barang ikut pesanan toko hanya
            // bila dokumennya belum dibuat.
            $order->forceFill(['shipment_order_id' => $existing->id])->save();
            $this->refresh($order, $existing);

            return $existing;
        }

        $shipment = new ShipmentOrder($this->attributes($order));
        $this->applyShipBy($order, $shipment);
        $shipment->save();
        $this->replaceItems($order, $shipment);

        // Gudang pengirim dipilih otomatis (lihat WarehouseAssigner).
        $warehouseId = app(\App\Services\WarehouseAssigner::class)->pick($shipment, $order->account);

        if ($warehouseId !== (int) $shipment->warehouse_id) {
            $shipment->forceFill(['warehouse_id' => $warehouseId])->save();
        }

        $order->forceFill(['shipment_order_id' => $shipment->id])->save();
        ShipmentOrder::forgetFilterOptions();

        return $shipment;
    }

    /** Perbarui pesanan gudang yang sudah tertaut. */
    private function refresh(ChannelOrder $order, ShipmentOrder $shipment): void
    {
        $hasDocument = $shipment->outbounds()->exists();
        $fill = [
            'order_status' => $this->statusText($order),
            'buyer_name' => $order->buyer_name ?? $shipment->buyer_name,
            'courier' => $order->courier ?? $shipment->courier,
            'paid_at' => $order->paid_at ?? $shipment->paid_at,
        ];

        if (filled($order->tracking_number) && $order->tracking_number !== $shipment->tracking_number) {
            $taken = ShipmentOrder::query()
                ->where('tracking_number', $order->tracking_number)
                ->whereKeyNot($shipment->id)
                ->exists();

            if ($hasDocument || $taken) {
                $this->note($order, "Resi berubah menjadi {$order->tracking_number}, tetapi gudang masih memakai {$shipment->tracking_number}. Cek paketnya sebelum dikirim.");
            } else {
                $fill['tracking_number'] = $order->tracking_number;
            }
        }

        $shipment->fill($fill);
        $this->applyShipBy($order, $shipment);
        $shipment->save();

        if ($order->items->isEmpty() || $order->items->contains(fn (ChannelOrderItem $item) => $item->product_id === null)) {
            return;
        }

        if ($this->lines($order)->all() == $this->shipmentLines($shipment)->all()) {
            return;
        }

        if ($hasDocument) {
            $this->note($order, 'Isi pesanan berubah di marketplace setelah gudang mulai mengemas. Cek dokumen kirimnya.');

            return;
        }

        $this->replaceItems($order, $shipment);
    }

    /**
     * Batal di marketplace diteruskan ke pesanan gudang (ditandai sistem,
     * bukan orang), dan dicabut lagi bila marketplace membatalkan
     * pembatalannya, selama gudang belum menandainya sendiri.
     */
    private function syncCancellation(ChannelOrder $order, ShipmentOrder $shipment): void
    {
        $cancelled = $order->status === ChannelOrder::STATUS_CANCELLED
            || ShipmentOrder::looksCancelled($order->external_status);

        if ($cancelled && ! $shipment->isCancelled()) {
            $shipment->forceFill([
                'cancelled_at' => now(),
                'cancelled_by' => null,
                'cancellation_reason' => null,
            ])->save();

            // Sama seperti Import Resi: pengajuan yang masih antre ditarik
            // supaya tidak disetujui lalu mengurangi stok.
            $shipment->outbounds()
                ->where('status', Outbound::STATUS_PENDING)
                ->update(['status' => Outbound::STATUS_DRAFT, 'submitted_at' => null, 'submitted_by' => null]);

            return;
        }

        if (! $cancelled && $shipment->isCancelled() && ! $shipment->isCancelledByHand()
            && in_array($order->status, [ChannelOrder::STATUS_TO_SHIP, ChannelOrder::STATUS_SHIPPED], true)) {
            $shipment->forceFill(['cancelled_at' => null])->save();
        }
    }

    /** @return array<string, mixed> */
    private function attributes(ChannelOrder $order): array
    {
        return [
            'tracking_number' => $order->tracking_number,
            'order_number' => $order->external_order_id,
            'marketplace' => ChannelReturnLinker::marketplaceLabel($order->account->channel),
            'store_name' => $order->account->name,
            'buyer_name' => $order->buyer_name,
            'order_status' => $this->statusText($order),
            'courier' => $order->courier,
            'order_date' => $order->ordered_at ?? $order->paid_at ?? now(),
            'paid_at' => $order->paid_at,
        ];
    }

    /** Batas kirim dari marketplace dikunci, kecuali sudah diubah orang. */
    private function applyShipBy(ChannelOrder $order, ShipmentOrder $shipment): void
    {
        if ($order->ship_by_at === null || $shipment->ship_by_source === OrderPlanner::SOURCE_MANUAL) {
            return;
        }

        if ($shipment->ship_by?->equalTo($order->ship_by_at)) {
            return;
        }

        $shipment->forceFill([
            'ship_by' => $order->ship_by_at,
            'ship_by_source' => OrderPlanner::SOURCE_MARKETPLACE,
            'ship_by_set_at' => now(),
        ]);
    }

    private function statusText(ChannelOrder $order): string
    {
        return mb_substr((string) ($order->external_status ?: $order->status), 0, 255);
    }

    private function replaceItems(ChannelOrder $order, ShipmentOrder $shipment): void
    {
        $products = Product::query()
            ->whereKey($order->items->pluck('product_id')->filter()->unique()->values())
            ->pluck('sku', 'id');

        $shipment->items()->delete();

        foreach ($order->items as $item) {
            if ($item->quantity <= 0) {
                continue;
            }

            $shipment->items()->create([
                // SKU internal, supaya Cocokkan Ulang dan laporan memakai
                // kunci yang sama dengan resi hasil import.
                'sku' => $products[$item->product_id] ?? ($item->external_sku ?: '-'),
                'product_name' => $item->name,
                'quantity' => $item->quantity,
                'amount' => $item->unit_price === null ? null : round((float) $item->unit_price * $item->quantity - (float) $item->discount_amount, 2),
                'product_id' => $item->product_id,
            ]);
        }

        $shipment->unsetRelation('items');
    }

    /** @return Collection<int, int> product_id => qty */
    private function lines(ChannelOrder $order): Collection
    {
        return $order->items
            ->filter(fn (ChannelOrderItem $item) => $item->quantity > 0)
            ->groupBy('product_id')
            ->map(fn (Collection $rows) => (int) $rows->sum('quantity'))
            ->sortKeys();
    }

    /** @return Collection<int, int> */
    private function shipmentLines(ShipmentOrder $shipment): Collection
    {
        return $shipment->items()->get(['product_id', 'quantity'])
            ->groupBy('product_id')
            ->map(fn (Collection $rows) => (int) $rows->sum('quantity'))
            ->sortKeys();
    }

    /** Pasangkan ulang barang yang belum dipetakan (pemetaan SKU baru). */
    private function remapItems(ChannelOrder $order): int
    {
        $items = $order->items()->whereNull('product_id')->get();

        if ($items->isEmpty()) {
            return 0;
        }

        $listings = ChannelListing::query()
            ->where('channel_account_id', $order->channel_account_id)
            ->whereNotNull('product_id')
            ->whereIn('external_product_id', $items->pluck('external_product_id')->filter()->unique()->values())
            ->get()
            ->keyBy(fn (ChannelListing $l) => $l->external_product_id.'|'.$l->external_variant_id);
        $bySku = Product::query()
            ->whereIn('sku', $items->pluck('external_sku')->filter()->unique()->values())
            ->pluck('id', 'sku');
        $mapped = 0;

        foreach ($items as $item) {
            $listing = $listings->get($item->external_product_id.'|'.$item->external_variant_id);
            $productId = $listing?->product_id ?? ($item->external_sku ? $bySku->get($item->external_sku) : null);

            if ($productId === null) {
                continue;
            }

            $product = Product::query()->with('bundleComponents.component:id,cost')->find($productId);
            $item->forceFill([
                'product_id' => $productId,
                'channel_listing_id' => $listing?->id ?? $item->channel_listing_id,
                'unit_cost' => $item->unit_cost ?? ($product ? $this->costs->cost($product) : null),
            ])->save();
            $mapped++;
        }

        if ($mapped > 0 && ! $order->items()->whereNull('product_id')->exists()) {
            $order->forceFill(['sync_error' => null])->save();
        }

        return $mapped;
    }

    private function note(ChannelOrder $order, string $message): void
    {
        $order->forceFill(['sync_error' => mb_substr($message, 0, 500)])->save();
    }
}
