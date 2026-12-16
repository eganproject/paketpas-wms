<?php

namespace Tests\Feature\Channels\Shopee;

use App\Jobs\Channels\PullChannelListings;
use App\Jobs\Channels\PullChannelOrders;
use App\Jobs\Channels\PushChannelPrices;
use App\Jobs\Channels\PushChannelStock;
use App\Jobs\Channels\RefreshChannelCredentials;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelSyncRun;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/** Pekerjaan sinkron lewat driver Shopee: rem panggilan, lanjutan, isolasi, penjadwal. */
class ShopeeSyncTest extends TestCase
{
    use InteractsWithChannels;
    use InteractsWithShopee;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShopee();
    }

    private function detailsFor(): \Closure
    {
        return fn (Request $r) => ['response' => ['order_list' => array_map(
            fn ($sn) => $this->orderDetail($sn),
            explode(',', $this->query($r)['order_sn_list']),
        )]];
    }

    public function test_a_long_backlog_stops_at_our_own_call_cap_and_resumes_from_the_last_complete_window(): void
    {
        $this->freezeSecond();
        config(['shopee.calls_per_minute' => 3, 'channels.polling.overlap_minutes' => 0]);
        $account = $this->shopeeAccount();
        $start = now()->subHours(30);
        $account->forceFill(['orders_synced_until' => $start])->save();

        $this->shopee('/api/v2/order/get_order_list', fn (Request $r) => ['response' => [
            'order_list' => [['order_sn' => 'SN-'.$this->query($r)['time_from']]], 'more' => false,
        ]]);
        $this->shopee('/api/v2/order/get_order_detail', $this->detailsFor());

        (new PullChannelOrders(1, $account->id))->handle();

        $account->refresh();
        $run = ChannelSyncRun::latest('id')->first();
        $this->assertSame('throttled', $run->status);
        $this->assertSame($start->copy()->addDay()->getTimestamp(), $account->orders_synced_until->getTimestamp());
        // Rem buatan sendiri: toko tidak diistirahatkan dan tidak dihitung gagal.
        $this->assertNull($account->throttled_until);
        $this->assertSame(0, $account->consecutive_failures);
        $this->assertSame(1, DB::table('channel_orders')->count());
        $this->assertCount(3, $this->shopeeCalls());
    }

    public function test_polling_fetches_the_tracking_number_of_processed_orders_so_they_reach_packing_without_a_push(): void
    {
        $account = $this->shopeeAccount();
        $this->listing($account, '9001', $this->product('SKU-A', 10));
        $this->shopee('/api/v2/order/get_order_list', ['response' => ['order_list' => [['order_sn' => 'SN1'], ['order_sn' => 'SN2']], 'more' => false]]);
        // SN1 diatur kirim di Seller Center (PROCESSED); SN2 belum (READY_TO_SHIP).
        $this->shopeeRoutes['/api/v2/order/get_order_detail'] = [
            ['response' => ['order_list' => [$this->orderDetail('SN1', 'PROCESSED'), $this->orderDetail('SN2')]]],
            ['response' => ['order_list' => [$this->orderDetail('SN1', 'PROCESSED')]]],
        ];
        $this->shopee('/api/v2/logistics/get_tracking_number', ['response' => ['tracking_number' => 'SPXID555']]);

        (new PullChannelOrders(1, $account->id))->handle();

        $this->assertSame('SPXID555', DB::table('channel_orders')->where('external_order_id', 'SN1')->value('tracking_number'));
        $this->assertNull(DB::table('channel_orders')->where('external_order_id', 'SN2')->value('tracking_number'));
        $this->assertSame(1, DB::table('shipment_orders')->where('tracking_number', 'SPXID555')->count(), 'langsung siap discan di QC Kemas');
        // Hanya pesanan yang statusnya sudah beresi yang diminta resinya.
        $this->assertCount(1, $this->shopeeCalls('/api/v2/logistics/get_tracking_number'));
    }

    public function test_tracking_backfill_respects_its_per_run_cap(): void
    {
        config(['channels.polling.tracking_backfill_per_run' => 1]);
        $account = $this->shopeeAccount();
        foreach (['SN1', 'SN2'] as $sn) {
            DB::table('channel_orders')->insert([
                'tenant_id' => 1, 'channel_account_id' => $account->id, 'external_order_id' => $sn,
                'status' => 'to_ship', 'external_status' => 'PROCESSED', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->shopee('/api/v2/order/get_order_list', ['response' => ['order_list' => [], 'more' => false]]);
        $this->shopee('/api/v2/order/get_order_detail', ['response' => ['order_list' => [$this->orderDetail('SN1', 'PROCESSED')]]]);
        $this->shopee('/api/v2/logistics/get_tracking_number', ['response' => ['tracking_number' => 'SPXID1']]);

        (new PullChannelOrders(1, $account->id))->handle();

        $this->assertCount(1, $this->shopeeCalls('/api/v2/logistics/get_tracking_number'));
        $this->assertSame(1, DB::table('channel_orders')->whereNotNull('tracking_number')->count());
    }

    public function test_shopee_timestamps_are_stored_in_the_app_time_zone(): void
    {
        $this->freezeSecond();
        $account = $this->shopeeAccount();
        $created = now()->subHours(3)->startOfMinute();
        $this->shopee('/api/v2/order/get_order_list', ['response' => ['order_list' => [['order_sn' => 'SN1']], 'more' => false]]);
        $this->shopee('/api/v2/order/get_order_detail', ['response' => ['order_list' => [
            $this->orderDetail('SN1', 'READY_TO_SHIP', ['create_time' => $created->getTimestamp()]),
        ]]]);

        (new PullChannelOrders(1, $account->id))->handle();

        $this->assertSame($created->format('Y-m-d H:i:s'), (string) DB::table('channel_orders')->value('ordered_at'));
        $this->assertSame(now()->getTimestamp(), $account->refresh()->orders_synced_until->getTimestamp());
    }

    public function test_a_catalog_pull_cut_by_a_rate_limit_resumes_where_it_stopped(): void
    {
        $account = $this->shopeeAccount();
        $base = fn (Request $r) => ['response' => ['item_list' => array_map(fn ($id) => [
            'item_id' => (int) $id, 'item_name' => 'Item '.$id, 'item_sku' => 'SKU-'.$id, 'has_model' => false,
        ], explode(',', $this->query($r)['item_id_list']))]];

        $this->shopee('/api/v2/product/get_item_list',
            ['response' => ['item' => [['item_id' => 1]], 'has_next_page' => true, 'next_offset' => 20]],
            ['error' => 'error_rate_limit', 'message' => 'slow'],
        );
        $this->shopee('/api/v2/product/get_item_base_info', $base);

        (new PullChannelListings(1, $account->id))->handle();

        $this->assertSame('throttled', ChannelSyncRun::latest('id')->value('status'));
        $this->assertSame('0:20', $account->refresh()->setting('listings_resume')['cursor']);
        $this->assertSame(1, ChannelListing::count());

        // Batas laju lewat; tarikan berikutnya mulai dari halaman yang terhenti.
        $this->travel(2)->minutes();
        $account->forceFill(['throttled_until' => null])->save();
        $this->shopeeRoutes['/api/v2/product/get_item_list'] = [
            ['response' => ['item' => [['item_id' => 2]], 'has_next_page' => false]],
            ['response' => ['item' => [], 'has_next_page' => false]],
        ];
        (new PullChannelListings(1, $account->id))->handle();

        $run = ChannelSyncRun::latest('id')->first();
        $this->assertSame('success', $run->status);
        $this->assertStringContainsString('lanjutan', $run->summary);
        $this->assertSame(2, ChannelListing::whereNull('removed_at')->count(), 'listing dari tarikan pertama tidak dianggap hilang');
        $this->assertNull($account->refresh()->setting('listings_resume'));
        $this->assertSame('0:20', $this->query($this->shopeeCalls('/api/v2/product/get_item_list')[2])['offset'] === '20' ? '0:20' : 'salah');
    }

    public function test_stock_push_for_one_tenant_never_touches_another_tenants_shop_or_stock(): void
    {
        config(['channels.sync_enabled' => true]);
        $shopA = $this->shopeeAccount('700001', ['stock_push_enabled' => true]);
        $this->listing($shopA, '9001', $this->product('SKU-SAMA', 5));

        $tenantB = $this->makeTenant('klien-b');
        $shopB = $this->as($tenantB, function () {
            $shop = $this->shopeeAccount('700002', ['stock_push_enabled' => true]);
            $this->listing($shop, '9001', $this->product('SKU-SAMA', 50));

            return $shop;
        });

        $this->shopee('/api/v2/product/update_stock', ['response' => ['success_list' => []]]);

        (new PushChannelStock(1, $shopA->id, 'schedule', null, true))->handle();
        // Pekerjaan tenant A yang menyebut toko B tidak melakukan apa pun.
        (new PushChannelStock(1, $shopB->id, 'schedule', null, true))->handle();

        $calls = $this->shopeeCalls('/api/v2/product/update_stock');
        $this->assertCount(1, $calls);
        $this->assertSame('700001', $this->query($calls[0])['shop_id']);
        $this->assertSame('AT-700001-rahasia', $this->query($calls[0])['access_token']);
        $this->assertSame(5, $calls[0]->data()['stock_list'][0]['seller_stock'][0]['stock']);
        $this->assertNull($this->as($tenantB, fn () => ChannelListing::first()->stock_pushed));
    }

    public function test_price_push_sends_only_changed_prices_above_the_floor_to_shopee(): void
    {
        config(['channels.sync_enabled' => true]);
        $shop = $this->shopeeAccount('700001');
        $shop->forceFill(['price_push_enabled' => true])->save();
        $ok = $this->product('SKU-OK', 0, ['cost' => 10000]);
        $ok->forceFill(['base_price' => 15000])->save();
        $low = $this->product('SKU-RUGI', 0, ['cost' => 10000]);
        $low->forceFill(['base_price' => 9000])->save();
        $this->listing($shop, '9001', $ok, '91');
        $this->listing($shop, '9002', $low);

        $this->shopee('/api/v2/product/update_price', ['response' => ['success_list' => []]]);

        (new PushChannelPrices(1, $shop->id))->handle();
        (new PushChannelPrices(1, $shop->id))->handle();

        $calls = $this->shopeeCalls('/api/v2/product/update_price');
        $this->assertCount(1, $calls);
        $this->assertEquals(['item_id' => 9001, 'price_list' => [['model_id' => 91, 'original_price' => 15000]]], $calls[0]->data());
        $this->assertSame('700001', $this->query($calls[0])['shop_id']);
    }

    public function test_dispatch_queues_token_refresh_and_catalog_pull_only_when_due(): void
    {
        Queue::fake();
        $due = $this->shopeeAccount('700001', expiresAt: now()->addMinutes(30));
        $fresh = $this->shopeeAccount('700002', expiresAt: now()->addHours(4));
        ChannelSyncRun::create([
            'channel_account_id' => $fresh->id, 'operation' => 'listings_pull', 'trigger' => 'schedule',
            'status' => 'success', 'started_at' => now()->subHour(),
        ]);

        app(TenantContext::class)->setFallback(null);
        $this->artisan('channels:dispatch')->assertSuccessful();

        Queue::assertPushed(RefreshChannelCredentials::class, 1);
        Queue::assertPushed(RefreshChannelCredentials::class, fn ($job) => $job->accountId === $due->id && $job->tenantId === 1);
        Queue::assertPushed(PullChannelListings::class, 1);
        Queue::assertPushed(PullChannelListings::class, fn ($job) => $job->accountId === $due->id);
    }

    public function test_the_refresh_job_renews_an_expiring_token(): void
    {
        $account = $this->shopeeAccount('700001', expiresAt: now()->addMinutes(30));
        $this->shopee('/api/v2/auth/access_token/get', ['access_token' => 'AT-BARU', 'refresh_token' => 'RT-BARU', 'expire_in' => 14400]);

        (new RefreshChannelCredentials(1, $account->id))->handle();

        $this->assertSame('AT-BARU', ChannelAccount::find($account->id)->credential('access_token'));
        $this->assertSame('success', ChannelSyncRun::latest('id')->value('status'));
    }

    public function test_the_sync_scheduler_is_off_unless_switched_on(): void
    {
        $this->assertFalse(config('channels.sync_enabled'));

        $commands = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command)->implode("\n");

        $this->assertStringNotContainsString('channels:dispatch', $commands);
        $this->assertStringNotContainsString('model:prune', $commands);
    }

    public function test_tokens_echoed_back_by_shopee_never_reach_the_sync_history_or_logs(): void
    {
        Log::spy();
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/order/get_order_list', ['error' => 'error_param', 'message' => 'bad access_token=AT-700001-rahasia partner_key='.self::PARTNER_KEY]);

        (new PullChannelOrders(1, $account->id))->handle();

        $run = ChannelSyncRun::latest('id')->first();
        $this->assertSame('failed', $run->status);
        $this->assertStringNotContainsString('AT-700001-rahasia', (string) $run->error);
        $this->assertStringNotContainsString('AT-700001-rahasia', (string) $account->refresh()->last_error);
        $this->assertStringNotContainsString(self::PARTNER_KEY, (string) $run->error);
        Log::shouldNotHaveReceived('error');
    }
}
