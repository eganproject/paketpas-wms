<?php

namespace App\Channels\Data;

use Carbon\CarbonImmutable;

/**
 * Satu retur/pengembalian marketplace dalam bentuk seragam.
 *
 * Alasan sudah diterjemahkan driver ke kunci Paketpas: failed_delivery,
 * wrong_item, damaged, not_as_described, changed_mind, missing, wrong_size,
 * other. Data pembeli sengaja tidak dibawa.
 */
final class ChannelReturnData
{
    /**
     * @param  list<array{external_product_id: string, external_variant_id: string, external_sku: ?string, quantity: int}>  $items
     */
    public function __construct(
        public readonly string $returnSn,
        public readonly string $orderSn,
        public readonly string $status,
        public readonly string $reason,
        public readonly array $items,
        public readonly bool $needsLogistics,
        public readonly bool $final = false,
        public readonly bool $goodsBack = false,
        public readonly ?string $trackingNumber = null,
        public readonly ?string $refundAmount = null,
        public readonly ?CarbonImmutable $createdAt = null,
        public readonly ?CarbonImmutable $updatedAt = null,
    ) {}

    /** Retur yang tidak akan berubah lagi. */
    public function isFinal(): bool
    {
        return $this->final;
    }

    /** Barang benar-benar dikirim balik ke gudang. */
    public function expectsGoodsBack(): bool
    {
        return $this->goodsBack;
    }
}
