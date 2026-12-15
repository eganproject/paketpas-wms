<?php

namespace Tests\Feature\Channels\TiktokShop;

use App\Jobs\Channels\PullChannelListings;
use App\Jobs\Channels\PullChannelOrders;
use App\Jobs\Channels\PullChannelReturns;
use App\Jobs\Channels\PushChannelPrices;
use App\Jobs\Channels\PushChannelStock;
use App\Jobs\Channels\RefreshChannelCredentials;
use App\Models\ChannelListing;
use App\Models\ChannelReturn;
use App\Models\ChannelSyncRun;
use App\Models\ReturnReceipt;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/** Pekerjaan sinkron lewat driver TikTok Shop: pesanan, stok, retur, isolasi tenant, penjadwal. */
class TiktokShopSyncTest extends TestCase
{
    use InteractsWithChannels;
    use InteractsWithTiktokShop;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTiktokShop();
    }

    public function test_the_order_job_stores_orders_and_the_completed_window(): void
    {
        $this->freezeSecond();
        config(['channels.polling.overlap_minutes' => 0]);
        $account = $this->tiktokAccount();
        $account->forceFill(['orders_synced_until' => now()->subHours(2)])->save();
        $this->tiktok('/order/orders/search', ['orders' => [$this->tiktokOrder('A1'), $this->tiktokOrder('A2', 'UNPAID')]]);

        (new PullChannelOrders(1, $account->id))->handle();

        $this->assertSame(['A1' => 'to_ship', 'A2' => 'unpaid'], DB::table('channel_orders')->orderBy('external_order_id')->pluck('status', 'external_order_id')->all());
        $this->assertSame(now()->getTimestamp(), $account->refresh()->orders_synced_until->getTimestamp());
        $this->assertSame('success', ChannelSyncRun::latest('id')->value('status'));
    }

    public function test_stock_is_pushed_only_when_it_changed(): void
    {
        config(['channels.sync_enabled' => true]);
        $account = $this->tiktokAccount('7495000001', ['stock_push_enabled' => true]);
        $a = $this->product('SKU-A', 10);
        $b = $this->product('SKU-B', 4);
        $la = $this->listing($account, 'P1', $a, 'S1');
        $lb = $this->listing($account, 'P1', $b, 'S2');
        $this->tiktok('/product/products/P1/inventory/update', []);

        (new PushChannelStock(1, $account->id))->handle();
        $this->assertSame([10, 4], [$la->refresh()->stock_pushed, $lb->refresh()->stock_pushed]);
        $this->assertCount(1, $this->tiktokCalls('/product/products/P1/inventory/update'));

        // Tidak ada yang berubah: tidak ada panggilan ke TikTok.
        (new PushChannelStock(1, $account->id))->handle();
        $this->assertCount(1, $this->tiktokCalls('/product/products/P1/inventory/update'));

        $b->forceFill(['stock' => 1])->save();
        (new PushChannelStock(1, $account->id))->handle();
        $calls = $this->tiktokCalls('/product/products/P1/inventory/update');
        $this->assertCount(2, $calls);
        $this->assertSame([['id' => 'S2', 'inventory' => [['warehouse_id' => 'WH-1', 'quantity' => 1]]]], $calls[1]->data()['skus']);
    }

    public function test_stock_push_for_one_tenant_never_touches_another_tenants_shop(): void
    {
        config(['channels.sync_enabled' => true]);
        $shopA = $this->tiktokAccount('7495000001', ['stock_push_enabled' => true]);
        $this->listing($shopA, 'P1', $this->product('SKU-SAMA', 5), 'S1');

        $tenantB = $this->makeTenant('klien-b');
        $shopB = $this->as($tenantB, function () {
            $shop = $this->tiktokAccount('7495000002', ['stock_push_enabled' => true]);
            $this->listing($shop, 'P1', $this->product('SKU-SAMA', 50), 'S1');

            return $shop;
        });
        $this->tiktok('/product/products/P1/inventory/update', []);

        (new PushChannelStock(1, $shopA->id, 'schedule', null, true))->handle();
        // Pekerjaan tenant A yang menyebut toko B tidak melakukan apa pun.
        (new PushChannelStock(1, $shopB->id, 'schedule', null, true))->handle();

        $calls = $this->tiktokCalls('/product/products/P1/inventory/update');
        $this->assertCount(1, $calls);
        $this->assertSame('CIPHER-7495000001', $this->query($calls[0])['shop_cipher']);
        $this->assertSame(['TT-AT-7495000001-rahasia'], $calls[0]->header('x-tts-access-token'));
        $this->assertSame(5, $calls[0]->data()['skus'][0]['inventory'][0]['quantity']);
        $this->assertNull($this->as($tenantB, fn () => ChannelListing::first()->stock_pushed));
    }

    public function test_price_push_sends_only_changed_prices_above_the_floor_to_tiktok(): void
    {
        config(['channels.sync_enabled' => true]);
        $account = $this->tiktokAccount();
        $account->forceFill(['price_push_enabled' => true])->save();
        $ok = $this->product('SKU-OK', 0, ['cost' => 10000]);
        $ok->forceFill(['base_price' => 15000])->save();
        $low = $this->product('SKU-RUGI', 0, ['cost' => 10000]);
        $low->forceFill(['base_price' => 9000])->save();
        $this->listing($account, 'P1', $ok, 'S1');
        $this->listing($account, 'P2', $low, 'S2');

        $this->tiktok('/product/products/P1/prices/update', []);

        (new PushChannelPrices(1, $account->id))->handle();
        (new PushChannelPrices(1, $account->id))->handle();

        $calls = $this->tiktokCalls('/product/products/P1/prices/update');
        $this->assertCount(1, $calls);
        $this->assertSame(['skus' => [['id' => 'S1', 'price' => ['amount' => '15000', 'currency' => 'IDR']]]], $calls[0]->data());
        $this->assertSame([], $this->tiktokCalls('/product/products/P2/prices/update'));
    }

    public function test_a_catalog_pull_matches_listings_to_products_by_seller_sku(): void
    {
        $account = $this->tiktokAccount();
        $product = $this->product('KAOS-H', 3);
        $this->tiktok('/product/products/search', ['products' => [
            ['id' => 'P1', 'title' => 'Kaos', 'status' => 'ACTIVATE', 'skus' => [['id' => 'S1', 'seller_sku' => 'KAOS-H', 'price' => ['sale_price' => '50000']]]],
        ]]);

        (new PullChannelListings(1, $account->id))->handle();

        $listing = ChannelListing::firstOrFail();
        $this->assertSame(['P1', 'S1', $product->id], [$listing->external_product_id, $listing->external_variant_id, $listing->product_id]);
    }

    public function test_a_shipped_back_return_becomes_a_draft_return_document_in_the_shops_tenant_only(): void
    {
        $tenantB = $this->makeTenant('klien-b');
        [$shopB, $product] = $this->as($tenantB, function () {
            $shop = $this->tiktokAccount('7495000002');
            $product = $this->product('KAOS-HITAM', 5);
            $this->listing($shop, 'P9', $product, 'SKU-ID-55');

            return [$shop, $product];
        });
        $this->tiktok('/return_refund/returns/search', ['return_orders' => [
            $this->tiktokReturn('R1'),
            $this->tiktokReturn('R2', ['return_type' => 'REFUND']),
        ]]);

        app(TenantContext::class)->setFallback(null);
        (new PullChannelReturns($tenantB->id, $shopB->id))->handle();

        [$return, $receipt] = $this->as($tenantB, function () {
            $return = ChannelReturn::where('external_return_id', 'R1')->firstOrFail();

            return [$return, $return->returnReceipt()->with('items')->firstOrFail()];
        });

        $this->assertSame(ChannelReturn::LINK_LINKED, $return->link_status);
        $this->assertSame(ReturnReceipt::STATUS_DRAFT, $receipt->status);
        $this->assertSame('TikTok Shop', $receipt->marketplace);
        $this->assertSame('RTR-R1', $receipt->tracking_number);
        $this->assertSame('ORD-R1', $receipt->reference);
        $this->assertSame([[$product->id, 2]], $receipt->items->map(fn ($i) => [$i->product_id, $i->quantity])->all());
        // Stok belum berubah sebelum gudang memeriksa dan menyetujui.
        $this->assertSame(5, $this->as($tenantB, fn () => $product->refresh()->stock));

        // Pengembalian dana saja: tidak ada dokumen gudang.
        $this->assertNull(DB::table('channel_returns')->where('external_return_id', 'R2')->value('return_receipt_id'));
        $this->assertSame([$tenantB->id], DB::table('return_receipts')->pluck('tenant_id')->map(fn ($t) => (int) $t)->unique()->values()->all());
        $this->assertSame(0, DB::table('channel_returns')->where('tenant_id', 1)->count());
    }

    public function test_return_pages_follow_page_tokens(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/return_refund/returns/search',
            ['return_orders' => [$this->tiktokReturn('R1')], 'next_page_token' => 'r2'],
            ['return_orders' => [$this->tiktokReturn('R2')]],
        );

        (new PullChannelReturns(1, $account->id))->handle();

        $this->assertSame(2, DB::table('channel_returns')->count());
        $this->assertSame('r2', $this->query($this->tiktokCalls('/return_refund/returns/search')[1])['page_token']);
    }

    public function test_dispatch_queues_jobs_for_tiktok_shops_like_any_other_channel(): void
    {
        Queue::fake();
        $due = $this->tiktokAccount('7495000001', expiresAt: now()->addMinutes(30));

        app(TenantContext::class)->setFallback(null);
        $this->artisan('channels:dispatch')->assertSuccessful();

        Queue::assertPushed(RefreshChannelCredentials::class, fn ($job) => $job->accountId === $due->id);
        Queue::assertPushed(PullChannelOrders::class, fn ($job) => $job->accountId === $due->id && $job->tenantId === 1);
    }

    public function test_the_sync_scheduler_is_off_unless_switched_on(): void
    {
        $this->assertFalse(config('channels.sync_enabled'));

        $commands = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command)->implode("\n");

        $this->assertStringNotContainsString('channels:dispatch', $commands);
    }

    public function test_tokens_and_the_app_secret_never_reach_the_sync_history_or_logs(): void
    {
        Log::spy();
        $account = $this->tiktokAccount();
        $this->tiktok('/order/orders/search', ['code' => 12052700, 'message' => 'bad access_token=TT-AT-7495000001-rahasia app_secret='.self::APP_SECRET]);

        (new PullChannelOrders(1, $account->id))->handle();

        $run = ChannelSyncRun::latest('id')->first();
        $this->assertSame('failed', $run->status);
        $this->assertStringNotContainsString('TT-AT-7495000001-rahasia', (string) $run->error);
        $this->assertStringNotContainsString(self::APP_SECRET, (string) $run->error);
        $this->assertStringNotContainsString('TT-AT-7495000001-rahasia', (string) $account->refresh()->last_error);
        Log::shouldNotHaveReceived('error');
    }
}
