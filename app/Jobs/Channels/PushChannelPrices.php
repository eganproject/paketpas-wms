<?php

namespace App\Jobs\Channels;

use App\Channels\ChannelRegistry;
use App\Channels\Contracts\SupportsPricePush;
use App\Channels\Data\PriceUpdate;
use App\Channels\Pricing\ChannelPriceCalculator;
use App\Channels\Pricing\PriceQuote;
use App\Channels\SecretRedactor;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelPricePush;
use App\Models\ChannelSyncRun;
use Illuminate\Contracts\Queue\ShouldBeUnique;

/**
 * Kirim harga jual ke satu toko. Hanya berjalan bila CHANNEL_SYNC_ENABLED
 * dan saklar kirim harga toko (price_push_enabled) sama-sama menyala.
 *
 *  - Hanya listing yang harganya berbeda dari kiriman terakhir yang dikirim,
 *    dikelompokkan per batch driver, di bawah jatah laju "prices".
 *  - Harga di bawah batas bawah (HPP + margin minimum) atau tanpa HPP tidak
 *    pernah dikirim: ditahan dan dicatat (sekali per alasan, bukan tiap jalan).
 *  - SKU tanpa harga dasar maupun harga tetap toko tidak disentuh.
 */
class PushChannelPrices extends ChannelAccountJob implements ShouldBeUnique
{
    public int $uniqueFor = 120;

    /**
     * @param  list<int>|null  $listingIds  null = semua listing yang dipetakan
     */
    public function __construct(int $tenantId, int $accountId, string $trigger = 'schedule', public ?array $listingIds = null)
    {
        parent::__construct($tenantId, $accountId, $trigger);
    }

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->accountId.':'.md5(json_encode($this->listingIds));
    }

    protected function budget(): string
    {
        return 'prices';
    }

    protected function operation(): string
    {
        return 'price_push';
    }

    public function process(ChannelRegistry $registry, ChannelPriceCalculator $calculator): void
    {
        if (! config('channels.sync_enabled')) {
            return;
        }

        $account = ChannelAccount::query()->find($this->accountId);

        if ($account === null || ! $account->price_push_enabled
            || ! $registry->has($account->channel)
            || ! $registry->for($account->channel) instanceof SupportsPricePush) {
            return;
        }

        $this->runForAccount(function (ChannelAccount $account, ChannelSyncRun $run) use ($registry, $calculator) {
            /** @var SupportsPricePush $driver */
            $driver = $registry->for($account->channel);

            $listings = ChannelListing::query()
                ->where('channel_account_id', $account->id)
                ->mapped()
                ->live()
                ->when($this->listingIds !== null, fn ($q) => $q->whereKey($this->listingIds))
                ->get();

            $quotes = $calculator->forListings($account, $listings);
            $held = 0;
            $toSend = collect();

            foreach ($listings as $listing) {
                $quote = $quotes[$listing->id] ?? null;

                if ($quote === null || $quote->status === PriceQuote::NO_PRICE) {
                    continue;
                }

                if (! $quote->sendable()) {
                    $held++;
                    $this->hold($account, $listing, $quote, $run);

                    continue;
                }

                if (self::changed($listing->price_pushed, $quote->price)) {
                    $toSend->push($listing);
                } elseif ($listing->price_push_error !== null) {
                    // Sudah terkirim sebelumnya, kini lolos lagi: hapus tanda ditahan.
                    $listing->forceFill(['price_push_error' => null])->save();
                }
            }

            if ($toSend->isEmpty()) {
                $account->forceFill(['last_price_push_at' => now()])->save();

                return [$held > 0 ? 'partial' : 'skipped', 0, $held > 0
                    ? "Tidak ada harga terkirim; {$held} ditahan batas bawah."
                    : 'Tidak ada harga yang berubah.'];
            }

            $toSend = $toSend
                ->sortBy(fn (ChannelListing $l) => $l->external_product_id."\0".$l->external_variant_id)
                ->values();
            $sent = 0;
            $failed = 0;

            foreach ($toSend->chunk(max(1, $driver->maxPriceBatch())) as $chunk) {
                $updates = $chunk->map(fn (ChannelListing $l) => new PriceUpdate(
                    $l->id, $l->external_product_id, $l->external_variant_id,
                    $quotes[$l->id]->formattedPrice(), $quotes[$l->id]->currency,
                ))->values()->all();

                $results = $driver->pushPrices($account, $updates);

                foreach ($chunk as $listing) {
                    $price = $quotes[$listing->id]->price;
                    $result = $results[$listing->id] ?? null;
                    $ok = $result?->ok === true;
                    $error = $ok ? null : SecretRedactor::message($result?->error ?? 'Tidak ada jawaban dari marketplace.', $account, 255);

                    ChannelPricePush::create([
                        'channel_account_id' => $account->id,
                        'channel_listing_id' => $listing->id,
                        'channel_sync_run_id' => $run->id,
                        'price' => $price,
                        'previous_price' => $listing->price_pushed,
                        'status' => $ok ? ChannelPricePush::STATUS_SENT : ChannelPricePush::STATUS_FAILED,
                        'error' => $error,
                    ]);

                    $listing->forceFill($ok
                        ? ['price_pushed' => $price, 'price_pushed_at' => now(), 'price_push_error' => null]
                        : ['price_push_error' => $error])->save();

                    $ok ? $sent++ : $failed++;
                }
            }

            $account->forceFill(['last_price_push_at' => now()])->save();

            $summary = "{$sent} terkirim, {$failed} ditolak marketplace".($held > 0 ? ", {$held} ditahan batas bawah" : '');

            return [$failed === 0 && $held === 0 ? 'success' : ($sent > 0 ? 'partial' : 'failed'), $sent, $summary];
        });
    }

    /** Harga berbeda dari kiriman terakhir (sampai sen). */
    public static function changed(mixed $pushed, ?float $price): bool
    {
        return $pushed === null || $price === null || round((float) $pushed, 2) !== round($price, 2);
    }

    /** Tahan harga yang tidak boleh dikirim; catat sekali per alasan/harga. */
    private function hold(ChannelAccount $account, ChannelListing $listing, PriceQuote $quote, ChannelSyncRun $run): void
    {
        $message = $quote->message();
        $marker = mb_substr($message.' ['.$quote->formattedPrice().']', 0, 255);

        if ($listing->price_push_error === $marker) {
            return;
        }

        ChannelPricePush::create([
            'channel_account_id' => $account->id,
            'channel_listing_id' => $listing->id,
            'channel_sync_run_id' => $run->id,
            'price' => $quote->price,
            'previous_price' => $listing->price_pushed,
            'status' => ChannelPricePush::STATUS_REJECTED,
            'error' => $message,
        ]);

        $listing->forceFill(['price_push_error' => $marker])->save();
    }
}
