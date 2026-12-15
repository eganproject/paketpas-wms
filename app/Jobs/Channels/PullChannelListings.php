<?php

namespace App\Jobs\Channels;

use App\Channels\ChannelRegistry;
use App\Channels\Exceptions\ChannelRateLimited;
use App\Channels\ListingSynchronizer;
use App\Models\ChannelAccount;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Carbon;

/** Tarik produk/varian toko dan cocokkan SKU-nya ke SKU internal. */
class PullChannelListings extends ChannelAccountJob implements ShouldBeUnique
{
    public int $uniqueFor = 1800;

    /** Titik lanjut tarikan yang terhenti, di channel_accounts.settings. */
    public const RESUME_KEY = 'listings_resume';

    /** Titik lanjut lebih tua dari ini dibuang: tarikan dimulai dari awal. */
    public const RESUME_HOURS = 6;

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->accountId;
    }

    protected function budget(): string
    {
        return 'listings';
    }

    protected function operation(): string
    {
        return 'listings_pull';
    }

    public function process(ChannelRegistry $registry, ListingSynchronizer $sync): void
    {
        $this->runForAccount(function (ChannelAccount $account) use ($registry, $sync) {
            $driver = $registry->for($account->channel);
            [$cursor, $seenAt] = $this->resumePoint($account);
            $resumed = $cursor !== null;
            $count = 0;
            $pages = 0;

            try {
                do {
                    $page = $driver->fetchListings($account, $cursor);
                    $count += $sync->upsert($account, $page->listings, $seenAt);
                    $cursor = $page->nextCursor;
                } while ($cursor !== null && ++$pages < 200);
            } catch (ChannelRateLimited $e) {
                // Katalog besar butuh banyak panggilan; bila batas laju
                // tercapai di tengah jalan, tarikan berikutnya melanjutkan
                // dari halaman ini, bukan mengulang dari awal.
                $this->remember($account, $cursor, $seenAt);

                throw $e;
            }

            $this->remember($account, $cursor, $seenAt);

            // Hanya tarikan yang lengkap boleh menandai listing lain terhapus.
            $removed = $cursor === null ? $sync->markMissingAsRemoved($account, $seenAt) : 0;

            return [
                $cursor === null ? 'success' : 'partial',
                $count,
                "{$count} listing, {$removed} hilang".($resumed ? ' (lanjutan)' : ''),
            ];
        });
    }

    /** @return array{0: ?string, 1: CarbonInterface} */
    private function resumePoint(ChannelAccount $account): array
    {
        $resume = $account->setting(self::RESUME_KEY);
        $seenAt = is_array($resume) && isset($resume['seen_at']) ? Carbon::parse($resume['seen_at']) : null;

        if ($seenAt === null || ! is_string($resume['cursor'] ?? null) || $seenAt->lt(now()->subHours(self::RESUME_HOURS))) {
            return [null, now()];
        }

        return [$resume['cursor'], $seenAt];
    }

    private function remember(ChannelAccount $account, ?string $cursor, CarbonInterface $seenAt): void
    {
        $settings = $account->settings ?? [];

        if ($cursor === null) {
            unset($settings[self::RESUME_KEY]);
        } else {
            $settings[self::RESUME_KEY] = ['cursor' => $cursor, 'seen_at' => $seenAt->toIso8601String()];
        }

        $account->forceFill(['settings' => $settings])->save();
    }
}
