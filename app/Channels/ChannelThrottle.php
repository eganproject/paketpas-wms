<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Rem laju panggilan API per toko.
 *
 * - Anggaran per menit per jenis pekerjaan (dari RateLimitPolicy driver).
 * - Bila marketplace membatasi (429) atau galat sementara beruntun, toko
 *   diistirahatkan dengan jeda yang berlipat (60 dtk, 2, 4, 8 menit... maks
 *   1 jam) plus acak kecil, supaya semua toko tidak kembali serentak.
 * - Sekali berhasil, hitungan galat kembali nol.
 */
class ChannelThrottle
{
    public function __construct(private readonly ChannelRegistry $registry)
    {
    }

    /** Ambil satu jatah panggilan. False = anggaran menit ini habis. */
    public function acquire(ChannelAccount $account, string $operation): bool
    {
        if ($account->isThrottled()) {
            return false;
        }

        $limit = $this->registry->for($account->channel)->rateLimits()->for($operation);

        return RateLimiter::attempt($this->key($account, $operation), $limit, fn () => true, 60) !== false;
    }

    /** Detik sampai jatah berikutnya tersedia. */
    public function availableIn(ChannelAccount $account, string $operation): int
    {
        if ($account->isThrottled()) {
            return max(1, (int) now()->diffInSeconds($account->throttled_until, true));
        }

        return max(1, RateLimiter::availableIn($this->key($account, $operation)));
    }

    public function recordSuccess(ChannelAccount $account): void
    {
        if ($account->consecutive_failures !== 0 || $account->throttled_until !== null) {
            $account->forceFill(['consecutive_failures' => 0, 'throttled_until' => null])->save();
        }
    }

    /** @return int detik istirahat */
    public function recordRateLimited(ChannelAccount $account, ?int $retryAfter): int
    {
        return $this->pause($account, max($retryAfter ?? 0, $this->backoffSeconds($account->consecutive_failures + 1)));
    }

    /** @return int detik istirahat */
    public function recordFailure(ChannelAccount $account): int
    {
        return $this->pause($account, $this->backoffSeconds($account->consecutive_failures + 1));
    }

    public function backoffSeconds(int $failures): int
    {
        $base = (int) config('channels.backoff.base_seconds', 60);
        $max = (int) config('channels.backoff.max_seconds', 3600);
        $seconds = min($max, $base * (2 ** max(0, min($failures, 20) - 1)));

        // Acak sampai 10% supaya toko-toko tidak kembali di detik yang sama.
        return min($max, $seconds + random_int(0, intdiv($seconds, 10)));
    }

    private function pause(ChannelAccount $account, int $seconds): int
    {
        $account->forceFill([
            'consecutive_failures' => min(65535, $account->consecutive_failures + 1),
            'throttled_until' => now()->addSeconds($seconds),
        ])->save();

        return $seconds;
    }

    private function key(ChannelAccount $account, string $operation): string
    {
        return "channels:{$account->tenant_id}:{$account->id}:{$operation}";
    }
}
