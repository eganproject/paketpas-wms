<?php

namespace Tests\Feature\Channels\Shopee;

use App\Models\ChannelAccount;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/** Push Shopee: tanda tangan, arah ke tenant pemilik toko, dan isolasi. */
class ShopeeWebhookTest extends TestCase
{
    use InteractsWithChannels;
    use InteractsWithShopee;
    use RefreshDatabase;

    private Tenant $tenantB;

    private ChannelAccount $shopA;

    private ChannelAccount $shopB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShopee();
        // Kirim stok & proses webhook hanya jalan bila saklar utama menyala.
        config(['channels.sync_enabled' => true]);

        $this->shopA = $this->shopeeAccount('700001');
        $this->tenantB = $this->makeTenant('klien-b');
        $this->shopB = $this->as($this->tenantB, fn () => $this->shopeeAccount('700002'));

        // Seperti produksi: webhook datang tanpa tenant cadangan.
        app(TenantContext::class)->setFallback(null);

        $this->shopee('/api/v2/order/get_order_detail', function (Request $r) {
            $shop = $this->query($r)['shop_id'];

            return ['response' => ['order_list' => [$this->orderDetail($this->query($r)['order_sn_list'], 'READY_TO_SHIP', [
                'item_list' => [[
                    'item_id' => 9001, 'model_id' => 0, 'item_sku' => 'SKU-'.$shop, 'item_name' => 'Barang',
                    'model_quantity_purchased' => 1, 'model_discounted_price' => 1000, 'order_item_id' => 1,
                ]],
            ])]]];
        });
    }

    private function push(array $body, ?string $signature = null)
    {
        $json = json_encode($body);

        return $this->call('POST', '/api/webhooks/channels/shopee', [], [], [], array_filter([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => $signature ?? $this->pushSignature($json),
        ], fn ($v) => $v !== ''), $json);
    }

    private function orderPush(string $shopId, string $orderSn, int $code = 3): array
    {
        return ['shop_id' => (int) $shopId, 'code' => $code, 'timestamp' => now()->getTimestamp(), 'data' => [
            'ordersn' => $orderSn, 'status' => 'READY_TO_SHIP', 'update_time' => now()->getTimestamp(),
        ]];
    }

    public function test_an_order_push_lands_only_in_the_tenant_that_owns_the_shop(): void
    {
        $this->push($this->orderPush('700002', 'SN-B1'))->assertOk();

        $this->assertSame(1, DB::table('channel_orders')->where('tenant_id', $this->tenantB->id)->where('external_order_id', 'SN-B1')->count());
        $this->assertSame(0, DB::table('channel_orders')->where('tenant_id', 1)->count());

        // Panggilan ke Shopee memakai token toko B, bukan toko A.
        $call = $this->shopeeCalls('/api/v2/order/get_order_detail')[0];
        $this->assertSame('700002', $this->query($call)['shop_id']);
        $this->assertSame('AT-700002-rahasia', $this->query($call)['access_token']);

        $event = DB::table('channel_webhook_events')->first();
        $this->assertSame($this->tenantB->id, (int) $event->tenant_id);
        $this->assertSame('processed', $event->status);
        $this->assertStringNotContainsString('pembeli', (string) $event->payload);
    }

    public function test_a_push_signed_with_the_partner_key_is_accepted_for_older_apps(): void
    {
        $body = $this->orderPush('700001', 'SN-A1');

        $this->push($body, $this->pushSignature(json_encode($body), self::PARTNER_KEY))->assertOk();

        $this->assertSame(1, DB::table('channel_orders')->where('tenant_id', 1)->count());
    }

    /** @return array<string, array{0: ?string}> */
    public static function badSignatures(): array
    {
        return [
            'wrong key' => ['kunci-salah'],
            'wrong url' => ['url'],
            'tampered body' => ['body'],
            'missing' => [''],
        ];
    }

    #[DataProvider('badSignatures')]
    public function test_pushes_with_a_bad_signature_are_rejected_without_touching_anything(string $case): void
    {
        $body = $this->orderPush('700001', 'SN-A1');
        $json = json_encode($body);

        $signature = match ($case) {
            'kunci-salah' => $this->pushSignature($json, 'kunci-salah'),
            'url' => $this->pushSignature($json, self::PUSH_KEY, 'https://penyerang.test/api/webhooks/channels/shopee'),
            'body' => $this->pushSignature(json_encode($this->orderPush('700001', 'SN-LAIN'))),
            default => '',
        };

        $this->push($body, $signature)->assertStatus(401);

        $this->assertSame(0, DB::table('channel_webhook_events')->count());
        $this->assertSame(0, DB::table('channel_orders')->count());
        $this->assertSame([], $this->shopeeCalls());
    }

    public function test_without_configured_keys_every_push_is_rejected(): void
    {
        config(['shopee.push_key' => null, 'shopee.partner_key' => null]);
        $body = $this->orderPush('700001', 'SN-A1');

        $this->push($body, hash_hmac('sha256', self::WEBHOOK_URL.'|'.json_encode($body), ''))->assertStatus(401);
        $this->assertSame(0, DB::table('channel_webhook_events')->count());
    }

    public function test_a_push_for_an_unknown_shop_is_acknowledged_and_ignored(): void
    {
        $this->push($this->orderPush('799999', 'SN-X'))->assertOk();

        $this->assertSame(0, DB::table('channel_webhook_events')->count());
        $this->assertSame([], $this->shopeeCalls());
    }

    public function test_a_tracking_number_push_fetches_the_order_once_and_keeps_the_tracking(): void
    {
        $this->shopeeRoutes['/api/v2/order/get_order_detail'] = [['response' => ['order_list' => [$this->orderDetail('SN-A1', 'PROCESSED')]]]];
        $this->shopee('/api/v2/logistics/get_tracking_number', ['response' => ['tracking_number' => 'SPXID999']]);

        $this->push($this->orderPush('700001', 'SN-A1', 4))->assertOk();

        $this->assertSame('SPXID999', DB::table('channel_orders')->where('external_order_id', 'SN-A1')->value('tracking_number'));
        $this->assertCount(1, $this->shopeeCalls('/api/v2/order/get_order_detail'));
        $this->assertCount(1, $this->shopeeCalls('/api/v2/logistics/get_tracking_number'));
    }

    public function test_a_deauthorization_push_stops_the_shop_without_any_api_call(): void
    {
        $this->push(['shop_id' => 700002, 'code' => 2, 'data' => ['shop_id' => 700002]])->assertOk();

        $this->assertSame(ChannelAccount::STATUS_EXPIRED, DB::table('channel_accounts')->where('id', $this->shopB->id)->value('status'));
        $this->assertSame(ChannelAccount::STATUS_CONNECTED, DB::table('channel_accounts')->where('id', $this->shopA->id)->value('status'));
        $this->assertSame([], $this->shopeeCalls());
    }

    public function test_other_push_codes_are_stored_and_ignored_without_api_calls(): void
    {
        $this->push(['shop_id' => 700001, 'code' => 8, 'data' => ['item_id' => 1]])->assertOk();

        $this->assertSame('ignored', DB::table('channel_webhook_events')->value('status'));
        $this->assertSame('shopee_8', DB::table('channel_webhook_events')->value('event_type'));
        $this->assertSame([], $this->shopeeCalls());
    }
}
