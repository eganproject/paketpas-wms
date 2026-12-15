<?php

namespace App\Channels\Data;

/** Isi webhook yang sudah diverifikasi dan diterjemahkan driver. */
final class WebhookMessage
{
    public const TYPE_ORDER = 'order';

    /** Pemilik toko mencabut akses Paketpas di marketplace. */
    public const TYPE_SHOP_DEAUTHORIZED = 'shop_deauthorized';

    /**
     * @param  array<string, mixed>  $payload  data yang perlu disimpan (tanpa rahasia)
     */
    public function __construct(
        public readonly string $externalShopId,
        public readonly string $eventType,
        public readonly array $payload,
        public readonly ?string $externalOrderId = null,
        public readonly string $environment = 'live',
    ) {}

    public function isOrderEvent(): bool
    {
        return $this->eventType === self::TYPE_ORDER && $this->externalOrderId !== null;
    }
}
