<?php

namespace App\Channels\Data;

final class StockUpdate
{
    public function __construct(
        public readonly int $listingId,
        public readonly string $externalProductId,
        public readonly string $externalVariantId,
        public readonly int $quantity,
    ) {
    }
}
