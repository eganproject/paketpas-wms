<?php

namespace App\Channels\Data;

/**
 * Harga baru satu listing. $price sudah lolos batas bawah dan sudah dalam
 * bentuk yang dikirim (mis. "15000" untuk IDR, "12.90" untuk MYR).
 */
final class PriceUpdate
{
    public function __construct(
        public readonly int $listingId,
        public readonly string $externalProductId,
        public readonly string $externalVariantId,
        public readonly string $price,
        public readonly string $currency,
    ) {}
}
