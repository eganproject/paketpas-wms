<?php

namespace Tests\Feature\Channels\Shopee;

use App\Channels\Data\PriceUpdate;
use App\Channels\Data\StockUpdate;
use App\Channels\Exceptions\ChannelAuthExpired;
use App\Channels\Exceptions\ChannelRateLimited;
use App\Channels\Shopee\ShopeeDriver;
use App\Channels\Shopee\ShopeeOrderMapper;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Pesanan, produk, stok, dan token lewat driver Shopee dengan balasan tiruan. */
class ShopeeDriverTest extends TestCase
{
    use InteractsWithShopee;
    use RefreshDatabase;

    private ShopeeDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShopee();
        $this->driver = app(ShopeeDriver::class);
    }

    // ------------------------------------------------------------ atur kirim

    public function test_arranging_shipment_drops_off_and_returns_the_new_waybill(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/order/get_order_detail', ['response' => ['order_list' => [$this->orderDetail('A1')]]]);
        $this->shopee('/api/v2/logistics/get_shipping_parameter', ['response' => [
            'info_needed' => ['pickup' => ['address_id', 'pickup_time_id'], 'dropoff' => []],
            'pickup' => ['address_list' => []],
        ]]);
        $this->shopee('/api/v2/logistics/ship_order', ['response' => []]);
        $this->shopee('/api/v2/logistics/get_tracking_number', ['response' => ['tracking_number' => 'SPXID777']]);

        $this->assertSame('SPXID777', $this->driver->arrangeShipment($account, 'A1', 'dropoff'));
        $this->assertArrayHasKey('dropoff', $this->shopeeCalls('/api/v2/logistics/ship_order')[0]->data());
    }

    public function test_a_non_integrated_courier_is_left_to_seller_center(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/order/get_order_detail', ['response' => ['order_list' => [$this->orderDetail('A1')]]]);
        $this->shopee('/api/v2/logistics/get_shipping_parameter', ['response' => ['info_needed' => ['non_integrated' => ['tracking_number']]]]);

        $this->expectException(\App\Channels\Exceptions\ChannelPermanentError::class);
        $this->driver->arrangeShipment($account, 'A1', 'dropoff');
    }

    // ---------------------------------------------------------------- pesanan

    public function test_orders_are_pulled_in_24_hour_windows_with_one_detail_call_per_page_and_no_tracking_calls(): void
    {
        $this->freezeSecond();
        $account = $this->shopeeAccount();
        $since = now()->subHours(30);

        $this->shopee('/api/v2/order/get_order_list',
            ['response' => ['order_list' => [['order_sn' => 'A1'], ['order_sn' => 'A2']], 'more' => true, 'next_cursor' => 'c2']],
            ['response' => ['order_list' => [['order_sn' => 'A3']], 'more' => false]],
            ['response' => ['order_list' => [['order_sn' => 'B1']], 'more' => false]],
        );
        $this->shopee('/api/v2/order/get_order_detail', function (Request $request) {
            $sns = explode(',', $this->query($request)['order_sn_list']);

            return ['response' => ['order_list' => array_map(fn ($sn) => $this->orderDetail($sn), $sns)]];
        });

        $page1 = $this->driver->fetchOrders($account, $since);
        $this->assertSame(['A1', 'A2'], array_map(fn ($o) => $o->externalOrderId, $page1->orders));
        $this->assertNotNull($page1->nextCursor);
        $this->assertNull($page1->syncedUntil);

        $page2 = $this->driver->fetchOrders($account, $since, $page1->nextCursor);
        $this->assertSame(['A3'], array_map(fn ($o) => $o->externalOrderId, $page2->orders));
        $this->assertSame($since->copy()->addDay()->getTimestamp(), $page2->syncedUntil->getTimestamp());
        $this->assertNotNull($page2->nextCursor);

        $page3 = $this->driver->fetchOrders($account, $since, $page2->nextCursor);
        $this->assertSame(['B1'], array_map(fn ($o) => $o->externalOrderId, $page3->orders));
        $this->assertNull($page3->nextCursor);
        $this->assertSame(now()->getTimestamp(), $page3->syncedUntil->getTimestamp());

        $lists = $this->shopeeCalls('/api/v2/order/get_order_list');
        $this->assertSame('c2', $this->query($lists[1])['cursor']);
        $this->assertSame((string) $since->getTimestamp(), $this->query($lists[0])['time_from']);
        $this->assertSame((string) $since->copy()->addDay()->getTimestamp(), $this->query($lists[0])['time_to']);
        $this->assertSame('update_time', $this->query($lists[0])['time_range_field']);
        $this->assertCount(3, $this->shopeeCalls('/api/v2/order/get_order_detail'));
        $this->assertCount(0, $this->shopeeCalls('/api/v2/logistics/get_tracking_number'));
    }

    public function test_order_details_never_ask_for_the_recipient_address(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/order/get_order_detail', ['response' => ['order_list' => [$this->orderDetail('A1')]]]);

        $this->driver->fetchOrder($account, 'A1');

        $fields = $this->query($this->shopeeCalls('/api/v2/order/get_order_detail')[0])['response_optional_fields'];
        $this->assertStringNotContainsString('recipient_address', $fields);
    }

    public function test_a_single_order_maps_items_amounts_and_fetches_tracking_once_when_shipped(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/order/get_order_detail', ['response' => ['order_list' => [$this->orderDetail('A1', 'SHIPPED', [
            'item_list' => [[
                'item_id' => 9001, 'model_id' => 55, 'item_sku' => 'INDUK', 'model_sku' => 'SKU-B', 'item_name' => 'Kaos',
                'model_name' => 'Merah', 'model_quantity_purchased' => 3, 'model_discounted_price' => 20000,
                'model_original_price' => 25000, 'order_item_id' => 7,
            ]],
        ])]]]);
        $this->shopee('/api/v2/logistics/get_tracking_number', ['response' => ['tracking_number' => 'SPXID123']]);

        $order = $this->driver->fetchOrder($account, 'A1');

        $this->assertSame(ChannelOrder::STATUS_SHIPPED, $order->status);
        $this->assertSame('SHIPPED', $order->externalStatus);
        $this->assertSame('SPXID123', $order->trackingNumber);
        $this->assertSame('SPX Standard', $order->courier);
        $this->assertSame('pembeli_A1', $order->buyerName);
        $this->assertSame('9001', $order->items[0]->externalProductId);
        $this->assertSame('55', $order->items[0]->externalVariantId);
        $this->assertSame('SKU-B', $order->items[0]->externalSku);
        $this->assertSame(3, $order->items[0]->quantity);
        $this->assertSame('25000.00', $order->items[0]->unitPrice);
        $this->assertSame('15000.00', $order->items[0]->discountAmount);
        $this->assertCount(1, $this->shopeeCalls('/api/v2/logistics/get_tracking_number'));
    }

    public function test_an_order_waiting_for_shipment_needs_no_tracking_call(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/order/get_order_detail', ['response' => ['order_list' => [$this->orderDetail('A1', 'READY_TO_SHIP')]]]);

        $order = $this->driver->fetchOrder($account, 'A1');

        $this->assertSame(ChannelOrder::STATUS_TO_SHIP, $order->status);
        $this->assertNull($order->trackingNumber);
        $this->assertCount(0, $this->shopeeCalls('/api/v2/logistics/get_tracking_number'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function statuses(): array
    {
        return [
            'unpaid' => ['UNPAID', ChannelOrder::STATUS_UNPAID],
            'in cancel stays to ship' => ['IN_CANCEL', ChannelOrder::STATUS_TO_SHIP],
            'to confirm receive' => ['TO_CONFIRM_RECEIVE', ChannelOrder::STATUS_DELIVERED],
            'completed' => ['COMPLETED', ChannelOrder::STATUS_COMPLETED],
            'cancelled' => ['CANCELLED', ChannelOrder::STATUS_CANCELLED],
            'to return' => ['TO_RETURN', ChannelOrder::STATUS_RETURNED],
            'unknown is flagged' => ['SOMETHING_NEW', ChannelOrder::STATUS_UNKNOWN],
        ];
    }

    #[DataProvider('statuses')]
    public function test_shopee_statuses_map_to_paketpas_statuses(string $shopee, string $expected): void
    {
        $this->assertSame($expected, ShopeeOrderMapper::status($shopee));
    }

    public function test_tracking_not_yet_issued_is_null_not_an_error(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/logistics/get_tracking_number', ['error' => 'logistics.tracking_number_not_exist', 'message' => 'not yet']);

        $this->assertNull($this->driver->trackingNumber($account, 'A1'));
    }

    // ----------------------------------------------------------------- produk

    public function test_listings_page_through_items_and_expand_models(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/product/get_item_list',
            ['response' => ['item' => [['item_id' => 1], ['item_id' => 2]], 'has_next_page' => true, 'next_offset' => 20]],
            ['response' => ['item' => [], 'has_next_page' => false]],
            ['response' => ['item' => [['item_id' => 3]], 'has_next_page' => false]],
        );
        $this->shopee('/api/v2/product/get_item_base_info', fn (Request $r) => ['response' => ['item_list' => array_map(fn ($id) => [
            'item_id' => (int) $id, 'item_name' => 'Item '.$id, 'item_status' => 'NORMAL', 'item_sku' => 'SKU-'.$id,
            'has_model' => (int) $id === 2,
            'price_info' => [['current_price' => 10000]], 'stock_info_v2' => ['summary_info' => ['total_available_stock' => 4]],
            'image' => ['image_url_list' => ['https://cf.shopee.co.id/file/'.$id]],
        ], explode(',', $this->query($r)['item_id_list']))]]);
        $this->shopee('/api/v2/product/get_model_list', ['response' => [
            'tier_variation' => [['name' => 'Warna', 'option_list' => [['option' => 'Merah'], ['option' => 'Biru']]]],
            'model' => [
                ['model_id' => 21, 'model_sku' => 'SKU-2M', 'tier_index' => [0], 'price_info' => [['current_price' => 11000]]],
                ['model_id' => 22, 'model_sku' => 'SKU-2B', 'tier_index' => [1], 'price_info' => [['current_price' => 12000]]],
            ],
        ]]);

        $page1 = $this->driver->fetchListings($account);
        $this->assertSame([['1', ''], ['2', '21'], ['2', '22']], array_map(fn ($l) => [$l->externalProductId, $l->externalVariantId], $page1->listings));
        $this->assertSame('SKU-2B', $page1->listings[2]->externalSku);
        $this->assertSame('Biru', $page1->listings[2]->variantName);
        $this->assertSame('0:20', $page1->nextCursor);

        $page2 = $this->driver->fetchListings($account, $page1->nextCursor);
        $this->assertSame([], $page2->listings);
        $this->assertSame('1:0', $page2->nextCursor, 'lanjut ke produk yang tidak ditampilkan (UNLIST)');

        $page3 = $this->driver->fetchListings($account, $page2->nextCursor);
        $this->assertSame(['3'], array_map(fn ($l) => $l->externalProductId, $page3->listings));
        $this->assertNull($page3->nextCursor);

        $this->assertSame('UNLIST', $this->query($this->shopeeCalls('/api/v2/product/get_item_list')[2])['item_status']);
        $this->assertCount(1, $this->shopeeCalls('/api/v2/product/get_model_list'));
    }

    // ------------------------------------------------------------------- stok

    public function test_stock_is_pushed_once_per_item_with_all_models_and_failures_reported_per_model(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/product/update_stock', fn (Request $r) => $r['item_id'] === 2
            ? ['response' => ['failure_list' => [['model_id' => 22, 'failed_reason' => 'Model terkunci']]]]
            : ['response' => ['success_list' => []]]);

        $results = $this->driver->pushStock($account, [
            new StockUpdate(10, '1', '', 5),
            new StockUpdate(11, '2', '21', 7),
            new StockUpdate(12, '2', '22', -3),
        ]);

        $calls = $this->shopeeCalls('/api/v2/product/update_stock');
        $this->assertCount(2, $calls);
        $this->assertSame(['item_id' => 1, 'stock_list' => [['model_id' => 0, 'seller_stock' => [['stock' => 5]]]]], $calls[0]->data());
        $this->assertSame([
            ['model_id' => 21, 'seller_stock' => [['stock' => 7]]],
            ['model_id' => 22, 'seller_stock' => [['stock' => 0]]],
        ], $calls[1]->data()['stock_list']);

        $this->assertTrue($results[10]->ok);
        $this->assertTrue($results[11]->ok);
        $this->assertFalse($results[12]->ok);
        $this->assertStringContainsString('Model terkunci', $results[12]->error);
    }

    public function test_a_rejected_item_fails_only_its_own_listings(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/product/update_stock', fn (Request $r) => $r['item_id'] === 1
            ? ['error' => 'product.error_item_not_found', 'message' => 'item deleted']
            : ['response' => []]);

        $results = $this->driver->pushStock($account, [new StockUpdate(10, '1', '', 5), new StockUpdate(11, '2', '', 5)]);

        $this->assertFalse($results[10]->ok);
        $this->assertTrue($results[11]->ok);
    }

    public function test_a_rate_limit_while_pushing_stops_the_batch(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/product/update_stock', ['error' => 'error_rate_limit', 'message' => 'slow down']);

        $this->expectException(ChannelRateLimited::class);

        $this->driver->pushStock($account, [new StockUpdate(10, '1', '', 5), new StockUpdate(11, '2', '', 5)]);
    }

    // ------------------------------------------------------------------ harga

    public function test_prices_are_pushed_once_per_item_with_model_ids_and_failures_per_model(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/product/update_price', fn (Request $r) => $r['item_id'] === 2
            ? ['response' => ['failure_list' => [['model_id' => 22, 'failed_reason' => 'Harga melewati batas']]]]
            : ['response' => ['success_list' => []]]);

        $results = $this->driver->pushPrices($account, [
            new PriceUpdate(10, '1', '', '15000', 'IDR'),
            new PriceUpdate(11, '2', '21', '27500', 'IDR'),
            new PriceUpdate(12, '2', '22', '30000', 'IDR'),
        ]);

        $calls = $this->shopeeCalls('/api/v2/product/update_price');
        $this->assertCount(2, $calls);
        $this->assertEquals(['item_id' => 1, 'price_list' => [['model_id' => 0, 'original_price' => 15000]]], $calls[0]->data());
        $this->assertEquals([
            ['model_id' => 21, 'original_price' => 27500],
            ['model_id' => 22, 'original_price' => 30000],
        ], $calls[1]->data()['price_list']);
        $this->assertSame('AT-700001-rahasia', $this->query($calls[0])['access_token']);

        $this->assertTrue($results[10]->ok);
        $this->assertTrue($results[11]->ok);
        $this->assertFalse($results[12]->ok);
        $this->assertStringContainsString('Harga melewati batas', $results[12]->error);
    }

    public function test_a_rejected_price_item_fails_only_its_own_listings(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/product/update_price', fn (Request $r) => $r['item_id'] === 1
            ? ['error' => 'product.error_param', 'message' => 'price invalid']
            : ['response' => []]);

        $results = $this->driver->pushPrices($account, [new PriceUpdate(10, '1', '', '1', 'IDR'), new PriceUpdate(11, '2', '', '5000', 'IDR')]);

        $this->assertFalse($results[10]->ok);
        $this->assertTrue($results[11]->ok);
    }

    public function test_a_rate_limit_while_pushing_prices_stops_the_batch(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/product/update_price', ['error' => 'error_rate_limit', 'message' => 'slow down']);

        $this->expectException(ChannelRateLimited::class);

        $this->driver->pushPrices($account, [new PriceUpdate(10, '1', '', '5000', 'IDR'), new PriceUpdate(11, '2', '', '5000', 'IDR')]);
    }

    // ------------------------------------------------------------------ token

    public function test_an_expiring_token_is_refreshed_before_the_call_and_stored_encrypted(): void
    {
        $account = $this->shopeeAccount('700001', expiresAt: now()->addMinutes(2));
        $this->shopee('/api/v2/auth/access_token/get', ['access_token' => 'AT-BARU', 'refresh_token' => 'RT-BARU', 'expire_in' => 14400]);
        $this->shopee('/api/v2/shop/get_shop_info', ['shop_name' => 'Toko']);

        $this->driver->get($account, '/api/v2/shop/get_shop_info');

        $refresh = $this->shopeeCalls('/api/v2/auth/access_token/get')[0];
        $this->assertSame(['refresh_token' => 'RT-700001-rahasia', 'shop_id' => 700001, 'partner_id' => self::PARTNER_ID], $refresh->data());
        $this->assertSame('AT-BARU', $this->query($this->shopeeCalls('/api/v2/shop/get_shop_info')[0])['access_token']);

        $fresh = ChannelAccount::find($account->id);
        $this->assertSame('RT-BARU', $fresh->credential('refresh_token'));
        $this->assertTrue($fresh->access_token_expires_at->gt(now()->addHours(3)));
    }

    public function test_a_rejected_token_is_refreshed_and_the_call_retried_once(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/shop/get_shop_info', ['error' => 'invalid_acceess_token', 'message' => 'bad'], ['shop_name' => 'OK']);
        $this->shopee('/api/v2/auth/access_token/get', ['access_token' => 'AT-BARU', 'refresh_token' => 'RT-BARU', 'expire_in' => 14400]);

        $this->assertSame('OK', $this->driver->get($account, '/api/v2/shop/get_shop_info')['shop_name']);
        $this->assertCount(1, $this->shopeeCalls('/api/v2/auth/access_token/get'));
        $this->assertCount(2, $this->shopeeCalls('/api/v2/shop/get_shop_info'));
    }

    public function test_a_token_rejected_twice_means_the_shop_must_reconnect(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/shop/get_shop_info', ['error' => 'invalid_acceess_token', 'message' => 'bad']);
        $this->shopee('/api/v2/auth/access_token/get', ['access_token' => 'AT-BARU', 'refresh_token' => 'RT-BARU']);

        $this->expectException(ChannelAuthExpired::class);

        try {
            $this->driver->get($account, '/api/v2/shop/get_shop_info');
        } finally {
            $this->assertCount(2, $this->shopeeCalls('/api/v2/shop/get_shop_info'));
        }
    }

    public function test_a_refused_refresh_token_marks_the_shop_expired(): void
    {
        $account = $this->shopeeAccount('700001', expiresAt: now()->subMinute());
        $this->shopee('/api/v2/auth/access_token/get', ['error' => 'error_param', 'message' => 'refresh_token used']);

        try {
            $this->driver->get($account, '/api/v2/shop/get_shop_info');
            $this->fail('Seharusnya gagal.');
        } catch (ChannelAuthExpired) {
        }

        $this->assertSame(ChannelAccount::STATUS_EXPIRED, ChannelAccount::find($account->id)->status);
        $this->assertCount(0, $this->shopeeCalls('/api/v2/shop/get_shop_info'));
    }

    public function test_a_concurrent_refresh_is_reused_instead_of_burning_the_refresh_token_twice(): void
    {
        $account = $this->shopeeAccount('700001', expiresAt: now()->addMinutes(2));
        $stale = ChannelAccount::find($account->id);
        $this->shopee('/api/v2/auth/access_token/get', ['access_token' => 'AT-BARU', 'refresh_token' => 'RT-BARU', 'expire_in' => 14400]);
        $this->shopee('/api/v2/shop/get_shop_info', ['shop_name' => 'Toko']);

        $this->driver->get($account, '/api/v2/shop/get_shop_info');
        // Proses lain masih memegang model lama yang tokennya hampir habis.
        $this->driver->get($stale, '/api/v2/shop/get_shop_info');

        $this->assertCount(1, $this->shopeeCalls('/api/v2/auth/access_token/get'));
        $this->assertSame('AT-BARU', $this->query($this->shopeeCalls('/api/v2/shop/get_shop_info')[1])['access_token']);
    }
}
