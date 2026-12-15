<?php

namespace App\Channels\Data;

/** Satu produk/varian di marketplace. */
final class ListingData
{
    public function __construct(
        public readonly string $externalProductId,
        public readonly string $externalVariantId = '',
        public readonly ?string $externalSku = null,
        public readonly ?string $title = null,
        public readonly ?string $variantName = null,
        public readonly ?string $price = null,
        public readonly ?int $stock = null,
        public readonly ?string $status = null,
        public readonly ?string $imageUrl = null,
    ) {
    }
}
