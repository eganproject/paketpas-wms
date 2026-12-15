<?php

namespace App\Jobs\Channels;

use App\Billing\BillingState;
use App\Channels\ChannelRegistry;
use App\Channels\ChannelSyncRecorder;
use App\Channels\ChannelThrottle;
use App\Channels\Exceptions\ChannelAuthExpired;
use App\Channels\Exceptions\ChannelBudgetExhausted;
use App\Channels\Exceptions\ChannelException;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Channels\Exceptions\ChannelRateLimited;
use App\Channels\SecretRedactor;
use App\Jobs\Concerns\TenantAwareJob;
use App\Models\ChannelAccount;
use App\Models\ChannelSyncRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Dasar pekerjaan sinkron satu toko: memeriksa toko masih aktif, mengambil
 * jatah laju, mencatat riwayat, dan menerjemahkan galat marketplace:
 *
 *  - dibatasi (429)     → toko diistirahatkan dengan jeda berlipat, dicoba lagi nanti
 *  - token kedaluwarsa  → toko ditandai "expired", berhenti sampai dihubungkan ulang
 *  - galat permanen     → dicatat, tidak diulang
 *  - galat sementara    → jeda berlipat, dicoba lagi nanti
 */
abstract class ChannelAccountJob implements ShouldQueue
{
    use Queueable;
    use TenantAwareJob;

    public int $tries = 5;

    /** Jenis pekerjaan untuk anggaran laju (orders | stock | listings). */
    abstract protected function budget(): string;

    /** Nama operasi di riwayat sinkron. */
    abstract protected function operation(): string;

    public function __construct(int $tenantId, public int $accountId, public string $trigger = 'schedule')
    {
        $this->forTenant($tenantId);
    }

    /**
     * @param  callable(ChannelAccount, ChannelSyncRun): array{0: string, 1: int, 2?: string}  $work
     *                                                                                                mengembalikan [status, jumlah item, ringkasan]
     */
    protected function runForAccount(callable $work, bool $needsStockPush = false): ?ChannelSyncRun
    {
        $account = ChannelAccount::query()->find($this->accountId);

        if ($account === null || ! $account->isUsable() || ($needsStockPush && ! $account->stock_push_enabled)) {
            return null;
        }

        // Langganan ditangguhkan/berhenti: pekerjaan yang terlanjur antre dibuang.
        if (app(BillingState::class)->isReadOnly((int) $account->tenant_id)) {
            return null;
        }

        $throttle = app(ChannelThrottle::class);
        $recorder = app(ChannelSyncRecorder::class);

        if (! app(ChannelRegistry::class)->has($account->channel)) {
            return null;
        }

        if (! $throttle->acquire($account, $this->budget())) {
            $this->release($throttle->availableIn($account, $this->budget()));

            return null;
        }

        $run = $recorder->start($account, $this->operation(), $this->trigger);

        try {
            [$status, $items, $summary] = $work($account, $run) + [2 => null];
            $throttle->recordSuccess($account);
            $account->forceFill(['last_error' => null])->save();

            return $recorder->finish($run, $status, $items, $summary);
        } catch (ChannelBudgetExhausted $e) {
            // Jatah panggilan buatan Paketpas sendiri habis: tunda saja,
            // toko tidak diistirahatkan dan tidak dihitung gagal.
            $recorder->fail($run, 'throttled', $e, $account);
            $this->release($e->retryAfterSeconds ?? 60);
        } catch (ChannelRateLimited $e) {
            $delay = $throttle->recordRateLimited($account, $e->retryAfterSeconds);
            $recorder->fail($run, 'throttled', $e, $account);
            $this->release($delay);
        } catch (ChannelAuthExpired $e) {
            $account->forceFill([
                'status' => ChannelAccount::STATUS_EXPIRED,
                'last_error' => SecretRedactor::message($e, $account),
            ])->save();
            $recorder->fail($run, 'failed', $e, $account);
        } catch (ChannelPermanentError $e) {
            $account->forceFill(['last_error' => SecretRedactor::message($e, $account)])->save();
            $recorder->fail($run, 'failed', $e, $account);
        } catch (ChannelException $e) {
            $delay = $throttle->recordFailure($account);
            $account->forceFill(['last_error' => SecretRedactor::message($e, $account)])->save();
            $recorder->fail($run, 'failed', $e, $account);
            $this->release($delay);
        } catch (Throwable $e) {
            // Galat lain (mis. galat HTTP yang memuat URL ber-token) jangan
            // sampai tercatat utuh di log/failed_jobs: dicatat tersensor,
            // lalu dilempar ulang tanpa pesan dan jejak aslinya.
            $message = SecretRedactor::message(class_basename($e).': '.$e->getMessage(), $account);
            $throttle->recordFailure($account);
            $account->forceFill(['last_error' => $message])->save();
            $recorder->fail($run, 'failed', $message, $account);

            throw new ChannelException($message);
        }

        return $run;
    }
}
