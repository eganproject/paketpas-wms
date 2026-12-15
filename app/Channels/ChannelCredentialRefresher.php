<?php

namespace App\Channels;

use App\Channels\Exceptions\ChannelAuthExpired;
use App\Models\ChannelAccount;
use Illuminate\Support\Facades\Cache;

/**
 * Memperbarui token toko dengan kunci per toko. Shopee memberi refresh
 * token sekali pakai: dua proses yang memperbarui bersamaan membuat salah
 * satunya memakai token yang sudah hangus, lalu toko harus dihubungkan
 * ulang. Jadi semua perbaruan lewat sini, satu per toko pada satu waktu.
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
        return Cache::lock('channel-credentials:'.$account->id, 60)->block(20, function () use ($account, $needed) {
            $fresh = ChannelAccount::query()->findOrFail($account->id);

            if (! $needed($fresh)) {
                $this->sync($account, $fresh);

                return false;
            }

            try {
                $credentials = $this->registry->for($fresh->channel)->refreshCredentials($fresh);
            } catch (ChannelAuthExpired $e) {
                $fresh->forceFill([
                    'status' => ChannelAccount::STATUS_EXPIRED,
                    'last_error' => SecretRedactor::message($e, $fresh),
                ])->save();
                $this->sync($account, $fresh);

                throw $e;
            }

            $fresh->storeCredentials($credentials);
            $this->sync($account, $fresh);

            return true;
        });
    }

    /** Model milik pemanggil ikut memakai token terbaru. */
    private function sync(ChannelAccount $target, ChannelAccount $fresh): void
    {
        if ($target !== $fresh) {
            $target->setRawAttributes($fresh->getAttributes(), true);
        }
    }
}
