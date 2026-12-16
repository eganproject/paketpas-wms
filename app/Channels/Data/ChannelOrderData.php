<?php

namespace App\Channels\Data;

use App\Models\ChannelOrder;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/** Pesanan marketplace dalam bentuk seragam. */
final class ChannelOrderData
{
    /**
     * @param  list<ChannelOrderItemData>  $items
     */
    public function __construct(
        public readonly string $externalOrderId,
        public readonly string $status,
        public readonly array $items,
        public readonly ?string $externalStatus = null,
        public readonly ?string $buyerName = null,
        public readonly string $currency = 'IDR',
        public readonly ?string $subtotalAmount = null,
        public readonly ?string $shippingFee = null,
        public readonly ?string $totalAmount = null,
        public readonly ?string $courier = null,
        public readonly ?string $trackingNumber = null,
        public readonly ?CarbonInterface $orderedAt = null,
        public readonly ?CarbonInterface $paidAt = null,
        public readonly ?CarbonInterface $shipByAt = null,
        public readonly ?CarbonInterface $updatedAt = null,
        // Catatan untuk gudang (mis. pesanan dikirim dalam beberapa paket),
        // disimpan di channel_orders.sync_error supaya terlihat di Pesanan Toko.
        public readonly ?string $notice = null,
    ) {
        if (! in_array($status, ChannelOrder::STATUSES, true)) {
            throw new InvalidArgumentException("Status pesanan tidak dikenal: {$status}");
        }

        if ($externalOrderId === '') {
            throw new InvalidArgumentException('Nomor pesanan marketplace kosong.');
        }
    }
}
