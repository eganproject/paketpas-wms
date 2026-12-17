<?php

namespace App\Channels\Data;

/**
 * Hasil membuat produk di toko tujuan. variants: indeks baris skus
 * PublishRequest => id varian marketplace ('' untuk produk tanpa variasi).
 */
final class PublishResult
{
    /** @param  array<int, string>  $variants */
    public function __construct(
        public readonly string $externalProductId,
        public readonly array $variants,
        public readonly ?string $status = null,
    ) {}
}
