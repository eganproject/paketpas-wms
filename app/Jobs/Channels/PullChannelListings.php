<?php

namespace App\Jobs\Channels;

use App\Channels\ChannelRegistry;
use App\Channels\ListingSynchronizer;
use App\Models\ChannelAccount;
use Illuminate\Contracts\Queue\ShouldBeUnique;

/** Tarik produk/varian toko dan cocokkan SKU-nya ke SKU internal. */
class PullChannelListings extends ChannelAccountJob implements ShouldBeUnique
{
    public int $uniqueFor = 1800;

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
            $seenAt = now();
            $cursor = null;
            $count = 0;
            $pages = 0;

            do {
                $page = $driver->fetchListings($account, $cursor);
                $count += $sync->upsert($account, $page->listings, $seenAt);
                $cursor = $page->nextCursor;
            } while ($cursor !== null && ++$pages < 200);

            // Hanya tarikan yang lengkap boleh menandai listing lain terhapus.
            $removed = $cursor === null ? $sync->markMissingAsRemoved($account, $seenAt) : 0;

            return [$cursor === null ? 'success' : 'partial', $count, "{$count} listing, {$removed} hilang"];
        });
    }
}
