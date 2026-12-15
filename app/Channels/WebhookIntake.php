<?php

namespace App\Channels;

use App\Billing\BillingState;
use App\Channels\Exceptions\InvalidWebhookSignature;
use App\Jobs\Channels\ProcessChannelWebhook;
use App\Models\ChannelAccount;
use App\Models\ChannelWebhookEvent;
use App\Models\Tenant;
use App\Tenancy\TenantContext;

/**
 * Pintu masuk webhook marketplace. Datang tanpa sesi, jadi tenant
 * ditentukan dari toko pengirim (channel + environment + id toko, unik
 * global). Push disimpan dulu lalu diproses di antrean, supaya jawaban ke
 * marketplace cepat dan push yang sama tidak diproses dua kali.
 */
class WebhookIntake
{
    public function __construct(private readonly ChannelRegistry $registry) {}

    /**
     * @return ChannelWebhookEvent|null null = toko tidak dikenal/nonaktif (diabaikan)
     *
     * @throws InvalidWebhookSignature
     */
    public function receive(string $channel, string $body, array $headers): ?ChannelWebhookEvent
    {
        $driver = $this->registry->for($channel);

        if (! $driver->verifyWebhook($body, $headers)) {
            throw new InvalidWebhookSignature('Tanda tangan webhook tidak sah.');
        }

        $message = $driver->parseWebhook($body, $headers);
        $context = TenantContext::current();

        $account = $context->withoutTenancy(fn () => ChannelAccount::query()
            ->where('channel', $channel)
            ->where('environment', $message->environment)
            ->where('external_shop_id', $message->externalShopId)
            ->first());

        if ($account === null || ! $account->is_active
            || ! Tenant::query()->whereKey($account->tenant_id)->where('is_active', true)->exists()
            || app(BillingState::class)->isReadOnly((int) $account->tenant_id)) {
            return null;
        }

        return $context->run((int) $account->tenant_id, function () use ($account, $message, $body) {
            $event = ChannelWebhookEvent::query()->firstOrCreate(
                ['channel_account_id' => $account->id, 'fingerprint' => hash('sha256', $body)],
                [
                    'event_type' => mb_substr($message->eventType, 0, 40),
                    'external_order_id' => $message->externalOrderId,
                    'payload' => $message->payload,
                ],
            );

            if ($event->wasRecentlyCreated) {
                $account->forceFill(['last_webhook_at' => now()])->save();
                ProcessChannelWebhook::dispatch((int) $account->tenant_id, $event->id);
            }

            return $event;
        });
    }
}
