<?php

namespace Tests\Feature\Channels;

use App\Channels\ChannelOrderIngestor;
use App\Channels\ChannelStockCalculator;
use App\Channels\ChannelStockNotifier;
use App\Channels\ChannelThrottle;
use App\Channels\Data\ChannelOrderItemData;
use App\Channels\Data\ListingData;
use App\Channels\Data\RateLimitPolicy;
use App\Channels\Exceptions\ChannelAuthExpired;
use App\Channels\Exceptions\ChannelRateLimited;
use App\Channels\ListingSynchronizer;
use App\Jobs\Channels\PullChannelListings;
use App\Jobs\Channels\PullChannelOrders;
use App\Jobs\Channels\PushChannelStock;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelOrder;
use App\Models\ChannelStockSync;
use App\Models\ChannelSyncRun;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ChannelSyncTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private ChannelAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        // Kirim stok & proses webhook hanya jalan bila saklar utama menyala.
        config(['channels.sync_enabled' => true]);
        $this->account = $this->account('SHOP-1', ['stock_push_enabled' => true]);
    }

    /* --------------------------------------------------------- pesanan --- */

    public function test_order_pull_ingests_orders_and_maps_items_by_listing_then_by_sku(): void
    {
        $a = $this->product('SKU-A', 10);
        $b = $this->product('SKU-B', 10);
        $this->listing($this->account, 'P-A', $a);

        $this->fake->addOrder('SHOP-1', $this->orderData('O-1', items: [
            new ChannelOrderItemData(2, 'P-A', '', 'SKU-MP-BEDA'),   // lewat listing
            new ChannelOrderItemData(1, 'P-B', '', 'SKU-B'),         // lewat SKU sama
            new ChannelOrderItemData(1, 'P-X', '', 'TIDAK-ADA'),     // belum dipetakan
        ]));

        (new PullChannelOrders(1, $this->account->id))->handle();

        $order = ChannelOrder::with('items')->where('external_order_id', 'O-1')->firstOrFail();
        $this->assertSame([$a->id, $b->id, null], $order->items->pluck('product_id')->all());
        $this->assertStringContainsString('TIDAK-ADA', $order->sync_error);

        $run = ChannelSyncRun::where('operation', 'orders_pull')->latest('id')->first();
        $this->assertSame(['orders_pull', 'success', 1], [$run->operation, $run->status, $run->items_count]);
        // Pesanan baru menahan stok: toko langsung dikirimi angka barunya.
        $this->assertTrue(ChannelSyncRun::where('operation', 'stock_push')->exists());
        $this->assertNotNull($this->account->refresh()->orders_synced_until);
        $this->assertNotNull($this->account->last_order_poll_at);
    }

    public function test_ingest_is_idempotent_and_ignores_stale_updates(): void
    {
        $ingestor = app(ChannelOrderIngestor::class);

        $ingestor->ingest($this->account, $this->orderData('O-1', 'to_ship', updatedAt: now()));
        $ingestor->ingest($this->account, $this->orderData('O-1', 'shipped', updatedAt: now()->addMinute()));
        // Webhook terlambat membawa status lama: diabaikan.
        $ingestor->ingest($this->account, $this->orderData('O-1', 'unpaid', updatedAt: now()->subHour()));

        $this->assertSame(1, ChannelOrder::count());
        $this->assertSame('shipped', ChannelOrder::value('status'));
        $this->assertSame(1, ChannelOrder::first()->items()->count());
    }

    public function test_unknown_status_is_rejected_by_the_data_object(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->orderData('O-1', 'READY_TO_SHIP');
    }

    public function test_paging_stops_at_the_page_limit_and_does_not_advance_the_watermark(): void
    {
        config(['channels.polling.max_pages' => 2]);
        $this->fake->pageSize = 1;
        foreach (range(1, 3) as $i) {
            $this->fake->addOrder('SHOP-1', $this->orderData("O-{$i}"));
        }

        (new PullChannelOrders(1, $this->account->id))->handle();

        $this->assertSame(2, ChannelOrder::count());
        $this->assertNull($this->account->refresh()->orders_synced_until);
        $this->assertSame('partial', ChannelSyncRun::latest('id')->value('status'));
    }

    /* --------------------------------------------------------- listing --- */

    public function test_listing_pull_auto_matches_by_sku_keeps_manual_matches_and_marks_missing(): void
    {
        $a = $this->product('SKU-A');
        $b = $this->product('SKU-B');
        $manual = $this->listing($this->account, 'P-MANUAL', $b);
        $gone = $this->listing($this->account, 'P-HILANG');

        $this->fake->addListing('SHOP-1', new ListingData('P-A', '', 'SKU-A', 'Barang A', price: '15000.00', stock: 3));
        $this->fake->addListing('SHOP-1', new ListingData('P-MANUAL', '', 'SKU-A', 'Dipasangkan manual'));
        $this->fake->addListing('SHOP-1', new ListingData('P-NEW', 'V-1', 'TIDAK-ADA', 'Baru'));

        (new PullChannelListings(1, $this->account->id))->handle();

        $auto = ChannelListing::where('external_product_id', 'P-A')->first();
        $this->assertSame([$a->id, 'auto', '15000.00', 3], [$auto->product_id, $auto->match_type, $auto->channel_price, $auto->channel_stock]);
        $this->assertSame($b->id, $manual->refresh()->product_id);
        $this->assertSame('manual', $manual->match_type);
        $this->assertNull(ChannelListing::where('external_product_id', 'P-NEW')->value('product_id'));
        $this->assertNotNull($gone->refresh()->removed_at);
    }

    /* ------------------------------------------------------------ stok --- */

    public function test_stock_push_sends_only_changed_listings(): void
    {
        $a = $this->product('SKU-A', 10);
        $b = $this->product('SKU-B', 4);
        $la = $this->listing($this->account, 'P-A', $a);
        $lb = $this->listing($this->account, 'P-B', $b);

        (new PushChannelStock(1, $this->account->id))->handle();
        $this->assertSame([10, 4], [$la->refresh()->stock_pushed, $lb->refresh()->stock_pushed]);
        $this->assertCount(2, $this->fake->stockPushes[0]['updates']);

        // Tidak ada yang berubah: tidak ada panggilan ke marketplace.
        (new PushChannelStock(1, $this->account->id))->handle();
        $this->assertSame(1, $this->fake->callCount('pushStock'));

        $b->forceFill(['stock' => 1])->save();
        (new PushChannelStock(1, $this->account->id))->handle();
        $this->assertSame(2, $this->fake->callCount('pushStock'));
        $this->assertSame([$lb->id], array_map(fn ($u) => $u->listingId, $this->fake->stockPushes[1]['updates']));

        // Rekonsiliasi penuh mengirim semuanya.
        (new PushChannelStock(1, $this->account->id, 'schedule', null, true))->handle();
        $this->assertCount(2, $this->fake->stockPushes[2]['updates']);
        $this->assertNotNull($this->account->refresh()->last_full_stock_push_at);
        $this->assertSame(5, ChannelStockSync::count());
    }

    public function test_nothing_is_pushed_while_stock_push_is_disabled(): void
    {
        $this->account->forceFill(['stock_push_enabled' => false])->save();
        $this->listing($this->account, 'P-A', $this->product('SKU-A', 10));

        (new PushChannelStock(1, $this->account->id))->handle();

        $this->assertSame(0, $this->fake->callCount('pushStock'));
        $this->assertSame(0, ChannelSyncRun::count());
    }

    public function test_rejected_listings_are_recorded_and_retried_next_time(): void
    {
        $l = $this->listing($this->account, 'P-A', $this->product('SKU-A', 10));
        $this->fake->rejectStock[$l->id] = 'item is banned';

        (new PushChannelStock(1, $this->account->id))->handle();

        $this->assertNull($l->refresh()->stock_pushed);
        $this->assertSame('item is banned', $l->stock_push_error);
        $this->assertSame('failed', ChannelStockSync::value('status'));
        $this->assertSame('failed', ChannelSyncRun::latest('id')->value('status'));
    }

    public function test_calculator_handles_bundles_open_orders_inactive_items_and_buffer(): void
    {
        $this->product('KOMP-1', 10);
        $this->product('KOMP-2', 9);
        $bundle = $this->bundle('PAKET', ['KOMP-1' => 2, 'KOMP-2' => 3]);
        $single = Product::where('sku', 'KOMP-1')->first();
        $off = $this->product('MATI', 50, ['is_active' => false]);

        $lBundle = $this->listing($this->account, 'P-PAKET', $bundle);
        $lSingle = $this->listing($this->account, 'P-K1', $single);
        $lOff = $this->listing($this->account, 'P-MATI', $off);

        $calc = app(ChannelStockCalculator::class);
        $listings = ChannelListing::all();

        $this->assertEquals([$lBundle->id => 3, $lSingle->id => 10, $lOff->id => 0], $calc->forListings($this->account, $listings));

        // Pesanan paket yang belum punya dokumen gudang menahan komponennya.
        app(ChannelOrderIngestor::class)->ingest($this->account, $this->orderData('O-1', 'unpaid', [
            new ChannelOrderItemData(1, 'P-PAKET', '', 'PAKET'),
        ]));
        $this->assertEquals([$lBundle->id => 2, $lSingle->id => 8, $lOff->id => 0], $calc->forListings($this->account, $listings));

        // Pesanan batal tidak menahan apa-apa.
        app(ChannelOrderIngestor::class)->ingest($this->account, $this->orderData('O-1', 'cancelled', [
            new ChannelOrderItemData(1, 'P-PAKET', '', 'PAKET'),
        ], now()->addMinute()));

        $this->account->forceFill(['settings' => ['stock_buffer' => 4]])->save();
        $this->assertEquals([$lBundle->id => 0, $lSingle->id => 6, $lOff->id => 0], $calc->forListings($this->account->refresh(), $listings));
    }

    /* ------------------------------------------- batas laju & galat --- */

    public function test_rate_limit_pauses_the_shop_with_growing_backoff_and_skips_calls_meanwhile(): void
    {
        $this->fake->failNextWith(new ChannelRateLimited('error_rate_limit', 30));

        (new PullChannelOrders(1, $this->account->id))->handle();

        $this->account->refresh();
        $this->assertSame(1, $this->account->consecutive_failures);
        $this->assertTrue($this->account->isThrottled());
        $this->assertGreaterThanOrEqual(60, now()->diffInSeconds($this->account->throttled_until, true) + 1);
        $this->assertSame('throttled', ChannelSyncRun::latest('id')->value('status'));

        // Selama diistirahatkan, tidak ada panggilan ke marketplace.
        (new PullChannelOrders(1, $this->account->id))->handle();
        $this->assertSame(1, $this->fake->callCount('fetchOrders'));

        // Setelah jeda lewat dan berhasil, hitungan galat kembali nol.
        $this->travel(2)->hours();
        (new PullChannelOrders(1, $this->account->id))->handle();
        $this->assertSame(0, $this->account->refresh()->consecutive_failures);
        $this->assertNull($this->account->throttled_until);
    }

    public function test_backoff_doubles_and_is_capped(): void
    {
        $throttle = app(ChannelThrottle::class);

        $this->assertEqualsWithDelta(60, $throttle->backoffSeconds(1), 6);
        $this->assertEqualsWithDelta(240, $throttle->backoffSeconds(3), 24);
        $this->assertSame(3600, $throttle->backoffSeconds(30));
    }

    public function test_per_minute_budget_limits_calls_per_shop(): void
    {
        $this->fake->policy = new RateLimitPolicy(['orders' => 2]);

        foreach (range(1, 4) as $i) {
            (new PullChannelOrders(1, $this->account->id))->handle();
        }

        $this->assertSame(2, $this->fake->callCount('fetchOrders'));
    }

    public function test_expired_authorization_marks_the_shop_and_stops_syncing(): void
    {
        $this->fake->failNextWith(new ChannelAuthExpired('access token expired'));

        (new PullChannelOrders(1, $this->account->id))->handle();
        (new PullChannelOrders(1, $this->account->id))->handle();

        $this->assertSame('expired', $this->account->refresh()->status);
        $this->assertSame(1, $this->fake->callCount('fetchOrders'));
    }

    public function test_listing_mapping_change_forces_a_fresh_push(): void
    {
        $l = $this->listing($this->account, 'P-A', $this->product('SKU-A', 10));
        (new PushChannelStock(1, $this->account->id))->handle();

        app(ListingSynchronizer::class)->mapManually($l->refresh(), $this->product('SKU-B', 10));
        (new PushChannelStock(1, $this->account->id))->handle();

        $this->assertSame(2, $this->fake->callCount('pushStock'));
    }

    public function test_nothing_is_pushed_while_the_master_switch_is_off(): void
    {
        config(['channels.sync_enabled' => false]);
        Queue::fake();
        $product = $this->product('SKU-A', 10);
        $this->listing($this->account, 'P-A', $product);

        (new PushChannelStock(1, $this->account->id))->handle();
        app(ChannelStockNotifier::class)->productsChanged([$product->id]);

        $this->assertSame(0, $this->fake->callCount('pushStock'));
        $this->assertSame(0, ChannelSyncRun::count());
        Queue::assertNothingPushed();
    }
}
