<?php

namespace Tests\Feature\Channels\Pricing;

use App\Channels\Exceptions\ChannelRateLimited;
use App\Jobs\Channels\PushChannelPrices;
use App\Models\ChannelAccount;
use App\Models\ChannelPricePush;
use App\Models\ChannelPriceRule;
use App\Models\ChannelSyncRun;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/**
 * Kirim harga: hanya yang berubah, per batch, di balik dua saklar, dan
 * tidak pernah di bawah batas bawah.
 */
class PushChannelPricesTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private ChannelAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        config(['channels.sync_enabled' => true]);
        $this->account = $this->account('SHOP-1');
        $this->account->forceFill(['price_push_enabled' => true])->save();
    }

    private function priced(string $sku, ?float $base, ?float $cost): Product
    {
        $product = $this->product($sku, 0, ['cost' => $cost]);
        $product->forceFill(['base_price' => $base])->save();

        return $product->refresh();
    }

    private function push(?ChannelAccount $account = null): void
    {
        (new PushChannelPrices(1, ($account ?? $this->account)->id))->handle();
    }

    /** @return list<int> */
    private function pushedListingIds(int $index): array
    {
        return array_map(fn ($u) => $u->listingId, $this->fake->pricePushes[$index]['updates']);
    }

    public function test_only_changed_prices_are_sent(): void
    {
        $a = $this->priced('A', 15000, 10000);
        $b = $this->priced('B', 20000, 10000);
        $la = $this->listing($this->account, 'P-A', $a);
        $lb = $this->listing($this->account, 'P-B', $b);

        $this->push();
        $this->assertSame([$la->id, $lb->id], $this->pushedListingIds(0));
        $this->assertSame('15000', $this->fake->pricePushes[0]['updates'][0]->price);
        $this->assertSame('IDR', $this->fake->pricePushes[0]['updates'][0]->currency);
        $this->assertSame('15000.00', $la->refresh()->price_pushed);

        // Tidak ada yang berubah: tidak ada panggilan.
        $this->push();
        $this->assertSame(1, $this->fake->callCount('pushPrices'));

        $b->forceFill(['base_price' => 21000])->save();
        $this->push();
        $this->assertSame([$lb->id], $this->pushedListingIds(1));
        $this->assertSame(3, ChannelPricePush::where('status', ChannelPricePush::STATUS_SENT)->count());
        $this->assertSame('20000.00', ChannelPricePush::latest('id')->value('previous_price'));
    }

    public function test_prices_are_sent_in_driver_sized_batches(): void
    {
        $this->fake->batchSize = 2;

        foreach (['A', 'B', 'C', 'D', 'E'] as $i => $sku) {
            $this->listing($this->account, 'P-'.$sku, $this->priced($sku, 10000 + $i, 5000));
        }

        $this->push();

        $this->assertSame(3, $this->fake->callCount('pushPrices'));
        $this->assertSame([2, 2, 1], array_map(fn ($p) => count($p['updates']), $this->fake->pricePushes));
    }

    public function test_a_price_below_the_floor_is_never_sent_and_is_logged_once(): void
    {
        ChannelPriceRule::create(['scope_key' => 'default', 'min_margin_percent' => 20]);
        $low = $this->priced('LOW', 11000, 10000);
        $ok = $this->priced('OK', 13000, 10000);
        $lLow = $this->listing($this->account, 'P-LOW', $low);
        $lOk = $this->listing($this->account, 'P-OK', $ok);

        $this->push();

        $this->assertSame([$lOk->id], $this->pushedListingIds(0));
        $this->assertNull($lLow->refresh()->price_pushed);
        $this->assertStringContainsString('batas bawah', $lLow->price_push_error);

        $rejected = ChannelPricePush::where('status', ChannelPricePush::STATUS_REJECTED)->get();
        $this->assertCount(1, $rejected);
        $this->assertSame($lLow->id, $rejected[0]->channel_listing_id);
        $this->assertSame('11000.00', $rejected[0]->price);
        // Catatan tidak memperlihatkan HPP.
        $this->assertStringNotContainsString('10000', (string) $rejected[0]->error);
        $this->assertSame('partial', ChannelSyncRun::where('operation', 'price_push')->latest('id')->value('status'));

        // Jalan berikutnya: masih ditahan, tidak dicatat ulang, tetap tidak dikirim.
        $this->push();
        $this->assertSame(1, ChannelPricePush::where('status', ChannelPricePush::STATUS_REJECTED)->count());
        $this->assertSame(1, $this->fake->callCount('pushPrices'));

        // Harga dinaikkan di atas batas: dikirim, tanda ditahan hilang.
        $low->forceFill(['base_price' => 12500])->save();
        $this->push();
        $this->assertSame([$lLow->id], $this->pushedListingIds(1));
        $this->assertNull($lLow->refresh()->price_push_error);
    }

    public function test_a_previously_sent_price_is_not_lowered_below_a_new_floor(): void
    {
        $product = $this->priced('A', 15000, 10000);
        $listing = $this->listing($this->account, 'P-A', $product);
        $this->push();

        // HPP naik: harga lama kini di bawah batas; harga baru yang lebih rendah pun tidak dikirim.
        $product->forceFill(['cost' => 16000, 'base_price' => 14000])->save();
        $this->push();

        $this->assertSame(1, $this->fake->callCount('pushPrices'));
        $this->assertSame('15000.00', $listing->refresh()->price_pushed);
        $this->assertNotNull($listing->price_push_error);
    }

    public function test_products_without_cost_are_held_and_without_price_are_left_alone(): void
    {
        $noCost = $this->listing($this->account, 'P-A', $this->priced('A', 10000, null));
        $noPrice = $this->listing($this->account, 'P-B', $this->priced('B', null, 5000));

        $this->push();

        $this->assertSame(0, $this->fake->callCount('pushPrices'));
        $this->assertStringContainsString('HPP', $noCost->refresh()->price_push_error);
        $this->assertNull($noPrice->refresh()->price_push_error);
        $this->assertSame(1, ChannelPricePush::count());
    }

    public function test_marketplace_rejections_are_recorded_and_retried_next_run(): void
    {
        $listing = $this->listing($this->account, 'P-A', $this->priced('A', 15000, 10000));
        $this->fake->rejectPrice[$listing->id] = 'Harga terlalu jauh dari harga lama';

        $this->push();

        $this->assertNull($listing->refresh()->price_pushed);
        $this->assertSame('Harga terlalu jauh dari harga lama', $listing->price_push_error);
        $this->assertSame(ChannelPricePush::STATUS_FAILED, ChannelPricePush::value('status'));
        $this->assertSame('failed', ChannelSyncRun::where('operation', 'price_push')->value('status'));

        unset($this->fake->rejectPrice[$listing->id]);
        $this->push();
        $this->assertSame('15000.00', $listing->refresh()->price_pushed);
    }

    public function test_nothing_is_sent_while_either_switch_is_off(): void
    {
        $this->listing($this->account, 'P-A', $this->priced('A', 15000, 10000));

        config(['channels.sync_enabled' => false]);
        $this->push();
        $this->assertSame(0, $this->fake->callCount('pushPrices'));

        config(['channels.sync_enabled' => true]);
        $this->account->forceFill(['price_push_enabled' => false])->save();
        $this->push();
        $this->assertSame(0, $this->fake->callCount('pushPrices'));
        $this->assertSame(0, ChannelSyncRun::where('operation', 'price_push')->count());

        // Saklar kirim stok tidak ikut menyalakan kirim harga, dan sebaliknya.
        $this->account->forceFill(['stock_push_enabled' => true])->save();
        $this->push();
        $this->assertSame(0, $this->fake->callCount('pushPrices'));
    }

    public function test_unmapped_and_removed_listings_are_skipped(): void
    {
        $product = $this->priced('A', 15000, 10000);
        $this->listing($this->account, 'P-X');
        $removed = $this->listing($this->account, 'P-R', $product);
        $removed->forceFill(['removed_at' => now()])->save();

        $this->push();

        $this->assertSame(0, $this->fake->callCount('pushPrices'));
    }

    public function test_a_rate_limit_pauses_the_shop_and_keeps_prices_pending(): void
    {
        $listing = $this->listing($this->account, 'P-A', $this->priced('A', 15000, 10000));
        $this->fake->failNextWith(new ChannelRateLimited('error_rate_limit', 30));

        $this->push();

        $this->assertTrue($this->account->refresh()->isThrottled());
        $this->assertNull($listing->refresh()->price_pushed);
        $this->assertSame('throttled', ChannelSyncRun::where('operation', 'price_push')->value('status'));
    }

    public function test_a_job_never_touches_another_tenants_store_or_prices(): void
    {
        $this->listing($this->account, 'P-A', $this->priced('A', 15000, 10000));
        $tenantB = $this->makeTenant('klien-b');
        [$shopB, $listingB] = $this->as($tenantB, function () {
            $shop = $this->account('SHOP-B');
            $shop->forceFill(['price_push_enabled' => true])->save();
            $product = $this->priced('A', 99000, 1000);

            return [$shop, $this->listing($shop, 'P-B', $product)];
        });

        // Pekerjaan tenant 1 yang menyebut toko tenant B tidak melakukan apa pun.
        $this->push($shopB);
        $this->assertSame(0, $this->fake->callCount('pushPrices'));

        $this->push();
        $this->assertSame('15000', $this->fake->pricePushes[0]['updates'][0]->price);

        $this->as($tenantB, fn () => (new PushChannelPrices($tenantB->id, $shopB->id))->handle());
        $this->assertSame('99000', $this->fake->pricePushes[1]['updates'][0]->price);
        $this->assertSame([$listingB->id], $this->pushedListingIds(1));
        $this->assertSame(1, $this->as($tenantB, fn () => ChannelPricePush::count()));
    }

    public function test_dispatcher_queues_price_pushes_only_for_stores_with_the_switch_on(): void
    {
        Queue::fake();
        $off = $this->account('SHOP-OFF');

        $this->artisan('channels:dispatch')->assertSuccessful();

        Queue::assertPushed(PushChannelPrices::class, fn (PushChannelPrices $job) => $job->accountId === $this->account->id && $job->tenantId === 1);
        Queue::assertNotPushed(PushChannelPrices::class, fn (PushChannelPrices $job) => $job->accountId === $off->id);

        // Baru saja dikirim: belum waktunya lagi.
        Queue::fake();
        $this->account->forceFill(['last_price_push_at' => now()])->save();
        $this->artisan('channels:dispatch')->assertSuccessful();
        Queue::assertNotPushed(PushChannelPrices::class);
    }
}
