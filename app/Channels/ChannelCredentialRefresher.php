<?php

namespace App\Channels;

use App\Channels\Contracts\SharesCredentials;
use App\Channels\Exceptions\ChannelAuthExpired;
use App\Models\ChannelAccount;
use Illuminate\Support\Facades\Cache;

/**
 * Memperbarui token toko dengan kunci per toko. Shopee memberi refresh
 * token sekali pakai: dua proses yang memperbarui bersamaan membuat salah
 * satunya memakai token yang sudah hangus, lalu toko harus dihubungkan
 * ulang. Jadi semua perbaruan lewat sini, satu per toko pada satu waktu.
 *
 * Toko yang berbagi token (SharesCredentials, mis. TikTok Shop) dikunci per
 * kelompok, dan token baru disimpan ke semua toko sekelompok di tenant yang
 * sama.
 */
class ChannelCredentialRefresher
{
    public function __construct(private readonly ChannelRegistry $registry) {}

    /** Perbarui bila access token habis dalam $withinMinutes menit. */
    public function refreshIfExpiring(ChannelAccount $account, int $withinMinutes): bool
    {
        return $this->locked($account, function (ChannelAccount $fresh) use ($withinMinutes) {
            $expiresAt = $fresh->access_token_expires_at;

            return $expiresAt === null || $expiresAt->lte(now()->addMinutes($withinMinutes));
        });
    }

    /**
     * Perbarui setelah marketplace menolak $rejectedToken. Bila proses lain
     * sudah memperbaruinya selama menunggu kunci, token baru itu dipakai.
     */
    public function refreshAfterRejection(ChannelAccount $account, #[\SensitiveParameter] ?string $rejectedToken): bool
    {
        return $this->locked($account, fn (ChannelAccount $fresh) => $fresh->credential('access_token') === $rejectedToken);
    }

    /**
     * @param  callable(ChannelAccount): bool  $needed
     */
    private function locked(ChannelAccount $account, callable $needed): bool
    {
        $driver = $this->registry->for($account->channel);
        $group = $driver instanceof SharesCredentials ? $driver->credentialGroup($account) : null;
        $lockKey = $group !== null
            ? 'channel-credentials:group:'.$account->tenant_id.':'.$account->channel.':'.$group
            : 'channel-credentials:'.$account->id;

        return Cache::lock($lockKey, 60)->block(20, function () use ($account, $needed, $driver, $group) {
            $fresh = ChannelAccount::query()->findOrFail($account->id);

            if (! $needed($fresh)) {
                $this->sync($account, $fresh);

                return false;
            }

            try {
                $credentials = $driver->refreshCredentials($fresh);
            } catch (ChannelAuthExpired $e) {
                $fresh->forceFill([
                    'status' => ChannelAccount::STATUS_EXPIRED,
                    'last_error' => SecretRedactor::message($e, $fresh),
                ])->save();
                $this->sync($account, $fresh);

                throw $e;
            }

            $fresh->storeCredentials($credentials);

            if ($group !== null) {
                $this->siblings($fresh, $driver, $group)->each->storeCredentials($credentials);
            }

            $this->sync($account, $fresh);

            return true;
        });
    }

    /**
     * Toko lain sekelompok token di tenant yang sama (scope tenant berlaku).
     *
     * @return \Illuminate\Support\Collection<int, ChannelAccount>
     */
    private function siblings(ChannelAccount $account, SharesCredentials $driver, string $group): \Illuminate\Support\Collection
    {
        return ChannelAccount::query()
            ->where('channel', $account->channel)
            ->where('environment', $account->environment)
            ->whereKeyNot($account->id)
            ->where('is_active', true)
            ->get()
            ->filter(fn (ChannelAccount $other) => $driver->credentialGroup($other) === $group)
            ->values();
    }

    /** Model milik pemanggil ikut memakai token terbaru. */
    private function sync(ChannelAccount $target, ChannelAccount $fresh): void
    {
        if ($target !== $fresh) {
            $target->setRawAttributes($fresh->getAttributes(), true);
        }
    }
}
