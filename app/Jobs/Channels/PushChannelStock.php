<?php

namespace App\Jobs\Channels;

use App\Channels\ChannelRegistry;
use App\Channels\ChannelStockCalculator;
use App\Channels\Data\StockUpdate;
use App\Channels\SecretRedactor;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelStockSync;
use App\Models\ChannelSyncRun;
use Illuminate\Contracts\Queue\ShouldBeUnique;

/**
 * Kirim stok ke satu toko. Hanya listing yang angkanya berbeda dari kiriman
 * terakhir yang dikirim; kirim ulang semua ($full) hanya untuk rekonsiliasi
 * harian. Tidak ada yang dikirim selama stock_push_enabled mati.
 */
class PushChannelStock extends ChannelAccountJob implements ShouldBeUnique
{
    public int $uniqueFor = 120;

    /**
     * @param  list<int>|null  $listingIds  null = semua listing yang dipetakan
     */
    public function __construct(int $tenantId, int $accountId, string $trigger = 'schedule', public ?array $listingIds = null, public bool $full = false)
    {
        parent::__construct($tenantId, $accountId, $trigger);
    }

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->accountId.':'.($this->full ? 'full' : md5(json_encode($this->listingIds)));
    }

    protected function budget(): string
    {
        return 'stock';
    }

    protected function operation(): string
    {
        return 'stock_push';
    }

    public function process(ChannelRegistry $registry, ChannelStockCalculator $calculator): void
    {
        // Saklar utama: tanpa CHANNEL_SYNC_ENABLED tidak ada stok yang dikirim.
        if (! config('channels.sync_enabled')) {
            return;
        }

        $this->runForAccount(function (ChannelAccount $account, ChannelSyncRun $run) use ($registry, $calculator) {
            $listings = ChannelListing::query()
                ->where('channel_account_id', $account->id)
                ->mapped()
                ->live()
                ->when($this->listingIds !== null, fn ($q) => $q->whereKey($this->listingIds))
                ->get();

            $desired = $calculator->forListings($account, $listings);
            $changed = $listings->filter(fn (ChannelListing $l) => isset($desired[$l->id])
                && ($this->full || $l->stock_pushed === null || $l->stock_pushed !== $desired[$l->id]))
                // Varian satu produk berdekatan: driver yang mengirim per
                // produk (Shopee) jadi butuh panggilan sesedikit mungkin.
                ->sortBy(fn (ChannelListing $l) => $l->external_product_id."\0".$l->external_variant_id)
                ->values();

            if ($changed->isEmpty()) {
                $this->touch($account);

                return ['skipped', 0, 'Tidak ada stok yang berubah.'];
            }

            $driver = $registry->for($account->channel);
            $sent = 0;
            $failed = 0;

            foreach ($changed->chunk(max(1, $driver->maxStockBatch())) as $chunk) {
                $updates = $chunk->map(fn (ChannelListing $l) => new StockUpdate(
                    $l->id, $l->external_product_id, $l->external_variant_id, $desired[$l->id],
                ))->values()->all();

                $results = $driver->pushStock($account, $updates);

                foreach ($chunk as $listing) {
                    $result = $results[$listing->id] ?? null;
                    $ok = $result?->ok === true;
                    $error = $ok ? null : SecretRedactor::message($result?->error ?? 'Tidak ada jawaban dari marketplace.', $account, 255);

                    ChannelStockSync::create([
                        'channel_account_id' => $account->id,
                        'channel_listing_id' => $listing->id,
                        'channel_sync_run_id' => $run->id,
                        'direction' => 'push',
                        'quantity' => $desired[$listing->id],
                        'previous_quantity' => $listing->stock_pushed,
                        'status' => $ok ? 'sent' : 'failed',
                        'error' => $error,
                    ]);

                    $listing->forceFill($ok
                        ? ['stock_pushed' => $desired[$listing->id], 'stock_pushed_at' => now(), 'stock_push_error' => null]
                        : ['stock_push_error' => $error])->save();

                    $ok ? $sent++ : $failed++;
                }
            }

            $this->touch($account);

            return [$failed === 0 ? 'success' : ($sent > 0 ? 'partial' : 'failed'), $sent, "{$sent} terkirim, {$failed} ditolak"];
        }, needsStockPush: true);
    }

    private function touch(ChannelAccount $account): void
    {
        $account->forceFill(array_filter([
            'last_stock_push_at' => now(),
            'last_full_stock_push_at' => $this->full ? now() : null,
        ]))->save();
    }
}
