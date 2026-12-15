<?php

namespace App\Jobs\Channels;

use App\Channels\ChannelRegistry;
use App\Channels\ChannelReturnLinker;
use App\Channels\Contracts\SupportsReturns;
use App\Models\ChannelAccount;
use App\Models\ChannelReturn;
use Illuminate\Contracts\Queue\ShouldBeUnique;

/**
 * Tarik retur toko dan siapkan dokumen retur gudangnya.
 *
 * 1. Retur baru: daftar retur per jendela waktu pengajuan, mulai dari
 *    returns_synced_until (tumpang tindih 10 menit).
 * 2. Retur lama yang masih menunggu resi/pemetaan: detailnya dicek ulang,
 *    dibatasi channels.returns.refresh_per_run per jalan.
 */
class PullChannelReturns extends ChannelAccountJob implements ShouldBeUnique
{
    public int $uniqueFor = 1800;

    /** Jendela waktu paling banyak per jalan; sisanya jalan berikutnya. */
    public const MAX_WINDOWS = 4;

    public const MAX_PAGES = 20;

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->accountId;
    }

    protected function budget(): string
    {
        return 'returns';
    }

    protected function operation(): string
    {
        return 'returns_pull';
    }

    public function process(ChannelRegistry $registry, ChannelReturnLinker $linker): void
    {
        $this->runForAccount(function (ChannelAccount $account) use ($registry, $linker) {
            $driver = $registry->for($account->channel);

            if (! $driver instanceof SupportsReturns) {
                return ['skipped', 0, 'Marketplace ini belum mendukung retur'];
            }

            $count = 0;
            $seen = [];
            $complete = true;
            $from = $account->returns_synced_until?->copy()->subMinutes(10)
                ?? now()->subDays((int) config('channels.returns.initial_days', 15));

            for ($window = 0; $window < self::MAX_WINDOWS && $from->lt(now()); $window++) {
                $to = $from->copy()->addDays($driver->returnWindowDays())->min(now());
                $page = 0;
                $cursor = null;

                do {
                    $result = $driver->fetchReturns($account, $from, $to, $cursor);
                    $cursor = $result['next'];

                    foreach ($result['returns'] as $data) {
                        $linker->record($account, $data);
                        $seen[] = $data->returnSn;
                        $count++;
                    }
                } while ($cursor !== null && ++$page < self::MAX_PAGES);

                if ($cursor !== null) {
                    // Jendela belum habis dibaca: ulangi dari jendela ini nanti.
                    $complete = false;
                    break;
                }

                $account->forceFill(['returns_synced_until' => $to])->save();
                $from = $to->copy();
            }

            $refreshed = $this->refreshPending($account, $driver, $linker, $seen);

            $documents = ChannelReturn::query()
                ->where('channel_account_id', $account->id)
                ->whereIn('external_return_id', array_merge($seen, $refreshed))
                ->where('link_status', ChannelReturn::LINK_LINKED)
                ->count();

            return [
                $complete ? 'success' : 'partial',
                $count + count($refreshed),
                "{$count} retur baru/berubah, ".count($refreshed)." dicek ulang, {$documents} punya dokumen gudang",
            ];
        });
    }

    /**
     * @param  list<string>  $skip  retur yang barusan sudah terbaca
     * @return list<string>
     */
    private function refreshPending(ChannelAccount $account, SupportsReturns $driver, ChannelReturnLinker $linker, array $skip): array
    {
        $pending = ChannelReturn::query()
            ->where('channel_account_id', $account->id)
            ->where('link_status', ChannelReturn::LINK_WAITING)
            ->where('is_final', false)
            ->whereNotIn('external_return_id', $skip)
            ->where('created_at', '>=', now()->subDays((int) config('channels.returns.refresh_days', 30)))
            ->where('updated_at', '<=', now()->subMinutes(30))
            ->orderBy('updated_at')
            ->limit((int) config('channels.returns.refresh_per_run', 10))
            ->pluck('external_return_id');

        $refreshed = [];

        foreach ($pending as $returnId) {
            $data = $driver->fetchReturn($account, $returnId);

            if ($data !== null) {
                $linker->record($account, $data);
            } else {
                // Tetap disentuh supaya antrean cek ulang bergilir.
                ChannelReturn::query()->where('channel_account_id', $account->id)
                    ->where('external_return_id', $returnId)->update(['updated_at' => now()]);
            }

            $refreshed[] = $returnId;
        }

        return $refreshed;
    }
}
