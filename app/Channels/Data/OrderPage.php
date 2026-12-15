<?php

namespace App\Channels\Data;

use Carbon\CarbonInterface;

final class OrderPage
{
    /**
     * @param  list<ChannelOrderData>  $orders
     * @param  CarbonInterface|null  $syncedUntil  batas waktu yang sudah pasti lengkap
     */
    public function __construct(
        public readonly array $orders,
        public readonly ?string $nextCursor = null,
        public readonly ?CarbonInterface $syncedUntil = null,
    ) {
    }
}
