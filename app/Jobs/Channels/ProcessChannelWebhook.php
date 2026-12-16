<?php

namespace App\Jobs\Channels;

use App\Channels\ChannelOrderIngestor;
use App\Channels\ChannelRegistry;
use App\Channels\ChannelStockNotifier;
use App\Channels\ChannelReturnLinker;
use App\Channels\ChannelThrottle;
use App\Channels\Contracts\SupportsReturns;
use App\Channels\Data\WebhookMessage;
use App\Channels\Exceptions\ChannelAuthExpired;
use App\Channels\Exceptions\ChannelBudgetExhausted;
use App\Channels\Exceptions\ChannelException;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Channels\Exceptions\ChannelRateLimited;
use App\Channels\SecretRedactor;
use App\Jobs\Concerns\TenantAwareJob;
use App\Models\ChannelAccount;
use App\Models\ChannelWebhookEvent;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Proses satu webhook yang sudah tersimpan: untuk perubahan pesanan, ambil
 * pesanan itu saja (satu panggilan API) lalu simpan; untuk perubahan retur
 * (bila driver mendukung retur), ambil retur itu saja lalu siapkan dokumen
 * retur gudangnya. Gagal = diulang
 * dengan jeda bertahap; polling tetap menutup yang terlewat.
 */
class ProcessChannelWebhook implements ShouldQueue
{
    use Queueable;
    use TenantAwareJob;

    public int $tries = 5;

    public function __construct(int $tenantId, public int $eventId)
    {
        $this->forTenant($tenantId);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    public function process(ChannelRegistry $registry, ChannelOrderIngestor $ingestor, ChannelThrottle $throttle, ChannelReturnLinker $linker, ChannelStockNotifier $notifier): void
    {
        $event = ChannelWebhookEvent::query()->find($this->eventId);

        if ($event === null || in_array($event->status, ['processed', 'ignored'], true)) {
            return;
        }

        $account = ChannelAccount::query()->find($event->channel_account_id);

        // Pemilik toko mencabut akses di marketplace: hentikan sinkron toko
        // itu sampai dihubungkan ulang. Tanpa panggilan API.
        if ($account !== null && $event->event_type === WebhookMessage::TYPE_SHOP_DEAUTHORIZED) {
            $account->forceFill([
                'status' => ChannelAccount::STATUS_EXPIRED,
                'last_error' => 'Akses toko dicabut dari marketplace. Hubungkan ulang toko.',
            ])->save();
            $event->forceFill(['status' => 'processed', 'processed_at' => now()])->save();

            return;
        }

        $driver = $account !== null && $registry->has($account->channel) ? $registry->for($account->channel) : null;
        $returnId = $event->event_type === WebhookMessage::TYPE_RETURN && filled($event->payload['return_id'] ?? null)
            ? (string) $event->payload['return_id']
            : null;
        $isOrder = $event->event_type === WebhookMessage::TYPE_ORDER && $event->external_order_id !== null;
        $isReturn = $returnId !== null && $driver instanceof SupportsReturns;

        // Sinkron pesanan & retur toko ini dimatikan (mis. masih ditangani
        // Optima) atau saklar utama mati: jangan panggil API, jangan simpan.
        if ($account === null || $driver === null || ! $account->isUsable() || (! $isOrder && ! $isReturn)
            || ! $account->order_sync_enabled || ! config('channels.sync_enabled')) {
            $event->forceFill(['status' => 'ignored', 'processed_at' => now()])->save();

            return;
        }

        $budget = $isOrder ? 'orders' : 'returns';

        if (! $throttle->acquire($account, $budget)) {
            $this->release($throttle->availableIn($account, $budget));

            return;
        }

        $event->increment('attempts');

        try {
            if ($isOrder) {
                $found = $driver->fetchOrder($account, $event->external_order_id);

                if ($found !== null) {
                    $ingestor->ingest($account, $found);
                    $notifier->productsChanged($ingestor->takeTouchedProducts());
                }
            } else {
                $found = $driver->fetchReturn($account, $returnId);

                if ($found !== null) {
                    $linker->record($account, $found);
                }
            }

            $throttle->recordSuccess($account);
            $event->forceFill(['status' => $found ? 'processed' : 'ignored', 'error' => null, 'processed_at' => now()])->save();
        } catch (ChannelBudgetExhausted $e) {
            $this->release($e->retryAfterSeconds ?? 60);
        } catch (ChannelRateLimited $e) {
            $event->forceFill(['error' => SecretRedactor::message($e, $account)])->save();
            $this->release($throttle->recordRateLimited($account, $e->retryAfterSeconds));
        } catch (ChannelAuthExpired $e) {
            $account->forceFill([
                'status' => ChannelAccount::STATUS_EXPIRED,
                'last_error' => SecretRedactor::message($e, $account),
            ])->save();
            $event->forceFill(['status' => 'failed', 'error' => SecretRedactor::message($e, $account)])->save();
        } catch (ChannelPermanentError $e) {
            $event->forceFill(['status' => 'failed', 'error' => SecretRedactor::message($e, $account)])->save();
        } catch (ChannelException $e) {
            $event->forceFill(['error' => SecretRedactor::message($e, $account)])->save();
            $this->release($throttle->recordFailure($account));
        } catch (Throwable $e) {
            $message = SecretRedactor::message(class_basename($e).': '.$e->getMessage(), $account);
            $event->forceFill(['error' => $message])->save();
            $throttle->recordFailure($account);

            throw new ChannelException($message);
        }
    }

    public function failed(?Throwable $e): void
    {
        if ($this->tenantId === null) {
            return;
        }

        TenantContext::current()->run($this->tenantId, function () use ($e) {
            $event = ChannelWebhookEvent::query()->find($this->eventId);
            $account = $event ? ChannelAccount::query()->find($event->channel_account_id) : null;
            $event?->forceFill(['status' => 'failed', 'error' => SecretRedactor::message((string) $e?->getMessage(), $account)])->save();
        });
    }
}
