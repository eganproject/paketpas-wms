<?php

namespace Tests\Feature\Channels;

use App\Channels\Drivers\FakeChannelDriver;
use App\Channels\Exceptions\ChannelRateLimited;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ChannelWebhookTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private Tenant $tenantB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        // Kirim stok & proses webhook hanya jalan bila saklar utama menyala.
        config(['channels.sync_enabled' => true]);

        // Tes webhook berjalan seperti produksi: tanpa tenant cadangan.
        $this->account('SHOP-A');
        $this->tenantB = $this->makeTenant('klien-b');
        $this->as($this->tenantB, fn () => $this->account('SHOP-B'));
        app(TenantContext::class)->setFallback(null);
    }

    private function push(array $body, ?string $signature = null, string $channel = 'fake')
    {
        $json = json_encode($body);

        return $this->call('POST', "/api/webhooks/channels/{$channel}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_FAKE_SIGNATURE' => $signature ?? FakeChannelDriver::sign($json),
        ], $json);
    }

    public function test_a_signed_order_webhook_is_routed_to_the_shops_tenant_and_processed(): void
    {
        $this->fake->addOrder('SHOP-B', $this->orderData('O-77', 'to_ship'));

        $this->push(['shop_id' => 'SHOP-B', 'type' => 'order', 'order_id' => 'O-77'])->assertOk();

        $event = DB::table('channel_webhook_events')->first();
        $this->assertSame($this->tenantB->id, (int) $event->tenant_id);
        $this->assertSame('processed', $event->status);
        $this->assertSame(1, DB::table('channel_orders')->where('tenant_id', $this->tenantB->id)->where('external_order_id', 'O-77')->count());
        $this->assertSame(0, DB::table('channel_orders')->where('tenant_id', 1)->count());
        $this->assertSame(1, $this->fake->callCount('fetchOrder'));
        $this->assertNotNull(DB::table('channel_accounts')->where('external_shop_id', 'SHOP-B')->value('last_webhook_at'));
    }

    public function test_the_same_push_twice_is_processed_once(): void
    {
        $this->fake->addOrder('SHOP-A', $this->orderData('O-1'));
        $body = ['shop_id' => 'SHOP-A', 'type' => 'order', 'order_id' => 'O-1'];

        $this->push($body)->assertOk();
        $this->push($body)->assertOk();

        $this->assertSame(1, DB::table('channel_webhook_events')->count());
        $this->assertSame(1, $this->fake->callCount('fetchOrder'));
    }

    public function test_bad_signature_is_rejected_and_nothing_is_stored(): void
    {
        $this->push(['shop_id' => 'SHOP-A', 'type' => 'order', 'order_id' => 'O-1'], 'palsu')->assertStatus(401);

        $this->assertSame(0, DB::table('channel_webhook_events')->count());
    }

    public function test_unknown_shop_is_acknowledged_but_ignored(): void
    {
        $this->push(['shop_id' => 'SHOP-ASING', 'type' => 'order', 'order_id' => 'O-1'])->assertOk();

        $this->assertSame(0, DB::table('channel_webhook_events')->count());
        $this->assertSame([], $this->fake->calls);
    }

    public function test_shop_of_an_inactive_tenant_is_ignored(): void
    {
        $this->tenantB->update(['is_active' => false]);

        $this->push(['shop_id' => 'SHOP-B', 'type' => 'order', 'order_id' => 'O-1'])->assertOk();

        $this->assertSame(0, DB::table('channel_webhook_events')->count());
    }

    public function test_unregistered_channel_is_404(): void
    {
        $this->push(['shop_id' => 'SHOP-A', 'type' => 'order'], channel: 'lazada')->assertNotFound();
    }

    public function test_non_order_events_are_stored_and_marked_ignored(): void
    {
        $this->push(['shop_id' => 'SHOP-A', 'type' => 'shop_update'])->assertOk();

        $this->assertSame('ignored', DB::table('channel_webhook_events')->value('status'));
        $this->assertSame([], $this->fake->calls);
    }

    public function test_rate_limited_processing_leaves_the_event_pending_for_retry(): void
    {
        $this->fake->addOrder('SHOP-A', $this->orderData('O-1'));
        $this->fake->failNextWith(new ChannelRateLimited('too many', 10));

        $this->push(['shop_id' => 'SHOP-A', 'type' => 'order', 'order_id' => 'O-1'])->assertOk();

        $event = DB::table('channel_webhook_events')->first();
        $this->assertSame('pending', $event->status);
        $this->assertNotNull(DB::table('channel_accounts')->where('external_shop_id', 'SHOP-A')->value('throttled_until'));
    }

    public function test_order_webhooks_are_ignored_while_order_sync_is_off_for_the_shop(): void
    {
        DB::table('channel_accounts')->where('external_shop_id', 'SHOP-A')->update(['order_sync_enabled' => false]);
        $this->fake->addOrder('SHOP-A', $this->orderData('O-1'));

        $this->push(['shop_id' => 'SHOP-A', 'type' => 'order', 'order_id' => 'O-1'])->assertOk();

        $this->assertSame('ignored', DB::table('channel_webhook_events')->value('status'));
        $this->assertSame(0, $this->fake->callCount('fetchOrder'));
        $this->assertSame(0, DB::table('channel_orders')->count());
    }

    public function test_order_webhooks_are_ignored_while_the_master_switch_is_off(): void
    {
        config(['channels.sync_enabled' => false]);
        $this->fake->addOrder('SHOP-A', $this->orderData('O-1'));

        $this->push(['shop_id' => 'SHOP-A', 'type' => 'order', 'order_id' => 'O-1'])->assertOk();

        $this->assertSame(0, $this->fake->callCount('fetchOrder'));
        $this->assertSame(0, DB::table('channel_orders')->count());
    }
}
