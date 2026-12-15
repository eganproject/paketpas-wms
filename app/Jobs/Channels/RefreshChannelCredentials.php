<?php

namespace App\Jobs\Channels;

use App\Channels\ChannelCredentialRefresher;
use App\Models\ChannelAccount;
use App\Models\ChannelSyncRun;
use Illuminate\Contracts\Queue\ShouldBeUnique;

/**
 * Perbarui access token toko sebelum kedaluwarsa (Shopee ± 4 jam).
 * Dijadwalkan channels:dispatch hanya untuk toko yang tokennya habis dalam
 * channels.credentials.refresh_before_minutes, jadi sekitar 6 kali sehari
 * per toko Shopee.
 */
class RefreshChannelCredentials extends ChannelAccountJob implements ShouldBeUnique
{
    public int $uniqueFor = 600;

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->accountId;
    }

    protected function budget(): string
    {
        return 'credentials';
    }

    protected function operation(): string
    {
        return 'credentials_refresh';
    }

    public function process(ChannelCredentialRefresher $refresher): void
    {
        $this->runForAccount(function (ChannelAccount $account, ChannelSyncRun $run) use ($refresher) {
            $refreshed = $refresher->refreshIfExpiring($account, (int) config('channels.credentials.refresh_before_minutes', 60));

            return $refreshed ? ['success', 1, 'Token diperbarui.'] : ['skipped', 0, 'Token masih berlaku.'];
        });
    }
}
