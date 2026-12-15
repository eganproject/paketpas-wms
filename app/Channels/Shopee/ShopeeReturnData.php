<?php

namespace App\Channels\Shopee;

use Carbon\CarbonImmutable;

/** Satu retur Shopee dalam bentuk yang dipakai Paketpas. */
final class ShopeeReturnData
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
        public readonly ?string $trackingNumber = null,
        public readonly ?string $refundAmount = null,
        public readonly ?CarbonImmutable $createdAt = null,
        public readonly ?CarbonImmutable $updatedAt = null,
    ) {}

    /** Retur yang tidak akan berubah lagi. */
    public function isFinal(): bool
    {
        return in_array($this->status, ShopeeReturns::FINAL_STATUSES, true);
    }

    /** Barang benar-benar dikirim balik ke gudang. */
    public function expectsGoodsBack(): bool
    {
        return $this->needsLogistics && ! in_array($this->status, ['CANCELLED', 'CLOSED'], true);
    }
}
