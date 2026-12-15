<?php

namespace Tests\Feature\Channels\TiktokShop;

use App\Models\ChannelAccount;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/** Webhook TikTok Shop: tanda tangan, arah ke tenant pemilik toko, isolasi. */
class TiktokShopWebhookTest extends TestCase
{
    use InteractsWithChannels;
    use InteractsWithTiktokShop;
    use RefreshDatabase;

    private Tenant $tenantB;

    private ChannelAccount $shopA;

    private ChannelAccount $shopB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTiktokShop();
        // Kirim stok & proses webhook hanya jalan bila saklar utama menyala.
        config(['channels.sync_enabled' => true]);

        $this->shopA = $this->tiktokAccount('7495000001');
        $this->tenantB = $this->makeTenant('klien-b');
        $this->shopB = $this->as($this->tenantB, fn () => $this->tiktokAccount('7495000002'));

        // Seperti produksi: webhook datang tanpa tenant cadangan.
        app(TenantContext::class)->setFallback(null);

        $this->tiktok('/order/orders', fn (Request $r) => ['orders' => [$this->tiktokOrder($this->query($r)['ids'])]]);
    }

    private function push(array $body, ?string $signature = null)
    {
        $json = json_encode($body);

        return $this->call('POST', '/api/webhooks/channels/tiktok_shop', [], [], [], array_filter([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => $signature ?? $this->webhookSignature($json),
        ], fn ($v) => $v !== ''), $json);
    }

    private function orderPush(string $shopId, string $orderId, int $type = 1): array
    {
        return ['type' => $type, 'tts_notification_id' => 'N'.$orderId, 'shop_id' => $shopId, 'timestamp' => now()->getTimestamp(), 'data' => [
            'order_id' => $orderId, 'order_status' => 'AWAITING_SHIPMENT', 'update_time' => now()->getTimestamp(),
        ]];
    }

    public function test_an_order_push_lands_only_in_the_tenant_that_owns_the_shop(): void
    {
        $this->push($this->orderPush('7495000002', 'B1'))->assertOk();

        $this->assertSame(1, DB::table('channel_orders')->where('tenant_id', $this->tenantB->id)->where('external_order_id', 'B1')->count());
        $this->assertSame(0, DB::table('channel_orders')->where('tenant_id', 1)->count());

        $call = $this->tiktokCalls('/order/orders')[0];
        $this->assertSame('CIPHER-7495000002', $this->query($call)['shop_cipher']);
        $this->assertSame(['TT-AT-7495000002-rahasia'], $call->header('x-tts-access-token'));

        $event = DB::table('channel_webhook_events')->first();
        $this->assertSame($this->tenantB->id, (int) $event->tenant_id);
        $this->assertSame('processed', $event->status);
        $this->assertStringNotContainsString('Rahasia', (string) $event->payload);
    }

    /** @return array<string, array{0: string}> */
    public static function badSignatures(): array
    {
        return [
            'wrong secret' => ['secret'],
            'wrong app key' => ['app'],
            'tampered body' => ['body'],
            'missing' => [''],
        ];
    }

    #[DataProvider('badSignatures')]
    public function test_pushes_with_a_bad_signature_are_rejected_without_touching_anything(string $case): void
    {
        $body = $this->orderPush('7495000001', 'A1');
        $json = json_encode($body);

        $signature = match ($case) {
            'secret' => $this->webhookSignature($json, 'rahasia-salah'),
            'app' => $this->webhookSignature($json, self::APP_SECRET, 'app-lain'),
            'body' => $this->webhookSignature(json_encode($this->orderPush('7495000001', 'LAIN'))),
            default => '',
        };

        $this->push($body, $signature)->assertStatus(401);

        $this->assertSame(0, DB::table('channel_webhook_events')->count());
        $this->assertSame([], $this->tiktokCalls());
    }

    public function test_without_configured_keys_every_push_is_rejected(): void
    {
        config(['tiktok_shop.app_secret' => null]);
        $body = $this->orderPush('7495000001', 'A1');

        $this->push($body, hash_hmac('sha256', self::APP_KEY.json_encode($body), ''))->assertStatus(401);
        $this->assertSame(0, DB::table('channel_webhook_events')->count());
    }

    public function test_a_push_for_an_unknown_shop_is_acknowledged_and_ignored(): void
    {
        $this->push($this->orderPush('7499999999', 'X'))->assertOk();

        $this->assertSame(0, DB::table('channel_webhook_events')->count());
        $this->assertSame([], $this->tiktokCalls());
    }

    public function test_a_cancellation_push_refreshes_the_order(): void
    {
        $this->tiktokRoutes['/order/orders'] = [['orders' => [$this->tiktokOrder('A1', 'CANCELLED')]]];

        $this->push($this->orderPush('7495000001', 'A1', 11))->assertOk();

        $this->assertSame('cancelled', TenantContext::current()->run(1, fn () => DB::table('channel_orders')->where('external_order_id', 'A1')->value('status')));
    }

    public function test_a_return_push_fetches_that_return_only_and_prepares_the_warehouse_draft(): void
    {
        TenantContext::current()->run(1, fn () => $this->listing($this->shopA, '', $this->product('KAOS-HITAM', 5), 'SKU-ID-55'));
        $this->tiktok('/return_refund/returns/search', ['return_orders' => [$this->tiktokReturn('R1')]]);

        $this->push(['type' => 12, 'shop_id' => '7495000001', 'data' => ['order_id' => 'ORD-R1', 'return_id' => 'R1', 'return_status' => 'BUYER_SHIPPED_ITEM']])->assertOk();

        $this->assertSame(['return_ids' => ['R1']], $this->tiktokCalls('/return_refund/returns/search')[0]->data());
        $return = DB::table('channel_returns')->first();
        $this->assertSame(1, (int) $return->tenant_id);
        $this->assertSame('R1', $return->external_return_id);
        $this->assertNotNull($return->return_receipt_id);
        $this->assertSame('processed', DB::table('channel_webhook_events')->value('status'));
    }

    public function test_a_deauthorization_push_stops_the_shop_without_any_api_call(): void
    {
        $this->push(['type' => 6, 'shop_id' => '7495000002', 'data' => ['message' => 'deauthorized']])->assertOk();

        $this->assertSame(ChannelAccount::STATUS_EXPIRED, DB::table('channel_accounts')->where('id', $this->shopB->id)->value('status'));
        $this->assertSame(ChannelAccount::STATUS_CONNECTED, DB::table('channel_accounts')->where('id', $this->shopA->id)->value('status'));
        $this->assertSame([], $this->tiktokCalls());
    }

    public function test_product_and_other_pushes_are_stored_and_ignored_without_api_calls(): void
    {
        $this->push(['type' => 5, 'shop_id' => '7495000001', 'data' => ['product_id' => '1']])->assertOk();
        $this->push(['type' => 7, 'shop_id' => '7495000001', 'data' => []])->assertOk();

        $this->assertSame(['tiktok_5', 'authorization_expiring'], DB::table('channel_webhook_events')->orderBy('id')->pluck('event_type')->all());
        $this->assertSame(['ignored', 'ignored'], DB::table('channel_webhook_events')->orderBy('id')->pluck('status')->all());
        $this->assertSame([], $this->tiktokCalls());
    }
}
