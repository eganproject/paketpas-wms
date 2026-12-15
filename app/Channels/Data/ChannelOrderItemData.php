<?php

namespace App\Channels\Data;

final class ChannelOrderItemData
{
    public function __construct(
        public readonly int $quantity,
        public readonly ?string $externalProductId = null,
        public readonly string $externalVariantId = '',
        public readonly ?string $externalSku = null,
        public readonly ?string $name = null,
        public readonly ?string $unitPrice = null,
        public readonly ?string $discountAmount = null,
        public readonly ?string $externalItemId = null,
    ) {
    }
}
