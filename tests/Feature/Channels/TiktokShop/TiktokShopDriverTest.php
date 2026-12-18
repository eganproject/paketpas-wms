<?php

namespace Tests\Feature\Channels\TiktokShop;

use App\Channels\Data\PriceUpdate;
use App\Channels\Data\StockUpdate;
use App\Channels\Exceptions\ChannelAuthExpired;
use App\Channels\Exceptions\ChannelRateLimited;
use App\Channels\TiktokShop\TiktokShopDriver;
use App\Channels\TiktokShop\TiktokShopOrderMapper;
use App\Models\ChannelAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/** Driver TikTok Shop: pesanan, katalog, stok, token. HTTP palsu saja. */
class TiktokShopDriverTest extends TestCase
{
    use InteractsWithChannels;
    use InteractsWithTiktokShop;
    use RefreshDatabase;

    private TiktokShopDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTiktokShop();
        $this->driver = app(TiktokShopDriver::class);
    }

    public function test_orders_are_pulled_in_24_hour_windows_by_update_time_with_page_tokens(): void
    {
        $this->freezeSecond();
        $account = $this->tiktokAccount();
        $since = now()->subHours(30);

        $this->tiktok('/order/orders/search',
            ['orders' => [$this->tiktokOrder('A1'), $this->tiktokOrder('A2')], 'next_page_token' => 'tok-2'],
            ['orders' => [$this->tiktokOrder('A3')], 'next_page_token' => ''],
            ['orders' => [$this->tiktokOrder('B1')]],
        );

        $first = $this->driver->fetchOrders($account, $since);
        $this->assertSame(['A1', 'A2'], array_map(fn ($o) => $o->externalOrderId, $first->orders));
        $this->assertNull($first->syncedUntil);

        $second = $this->driver->fetchOrders($account, $since, $first->nextCursor);
        $this->assertSame(['A3'], array_map(fn ($o) => $o->externalOrderId, $second->orders));
        $this->assertSame($since->getTimestamp() + 86400, $second->syncedUntil->getTimestamp());

        $third = $this->driver->fetchOrders($account, $since, $second->nextCursor);
        $this->assertNull($third->nextCursor);
        $this->assertSame(now()->getTimestamp(), $third->syncedUntil->getTimestamp());

        $calls = $this->tiktokCalls('/order/orders/search');
        $this->assertCount(3, $calls);
        $this->assertSame(['update_time_ge' => $since->getTimestamp(), 'update_time_lt' => $since->getTimestamp() + 86400], $calls[0]->data());
        $this->assertSame('tok-2', $this->query($calls[1])['page_token']);
        $this->assertSame('CIPHER-7495000001', $this->query($calls[0])['shop_cipher']);
        $this->assertSame('update_time', $this->query($calls[0])['sort_field']);
        // Isi pesanan sudah lengkap di hasil pencarian: tidak ada panggilan detail.
        $this->assertSame([], $this->tiktokCalls('/order/orders'));
    }

    public function test_an_order_maps_units_into_one_line_per_sku_without_buyer_data(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/order/orders', ['orders' => [$this->tiktokOrder('A1', 'IN_TRANSIT', ['tracking_number' => 'JX123'])]]);

        $order = $this->driver->fetchOrder($account, 'A1');

        $this->assertSame('A1', $this->query($this->tiktokCalls('/order/orders')[0])['ids']);
        $this->assertSame('shipped', $order->status);
        $this->assertSame('IN_TRANSIT', $order->externalStatus);
        $this->assertSame('JX123', $order->trackingNumber);
        $this->assertSame('34000.00', $order->totalAmount);
        $this->assertCount(1, $order->items);
        $item = $order->items[0];
        $this->assertSame(2, $item->quantity);
        $this->assertSame('1729001', $item->externalProductId);
        $this->assertSame('1729001-1', $item->externalVariantId);
        $this->assertSame('SKU-A', $item->externalSku);
        $this->assertSame('15000.00', $item->unitPrice);
        $this->assertSame('5000.00', $item->discountAmount);
        $this->assertStringNotContainsString('Rahasia', serialize($order));
        $this->assertNull($order->buyerName);
    }

    public function test_orders_shipped_by_tiktok_warehouses_are_skipped(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/order/orders/search', ['orders' => [
            $this->tiktokOrder('FBT1', 'AWAITING_SHIPMENT', ['fulfillment_type' => 'FULFILLMENT_BY_TIKTOK']),
            $this->tiktokOrder('OWN1'),
        ]]);

        $page = $this->driver->fetchOrders($account, now()->subHour());

        $this->assertSame(['OWN1'], array_map(fn ($o) => $o->externalOrderId, $page->orders));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function statuses(): array
    {
        return [
            'unpaid' => ['UNPAID', 'unpaid'],
            'on hold' => ['ON_HOLD', 'unpaid'],
            'awaiting shipment' => ['AWAITING_SHIPMENT', 'to_ship'],
            'awaiting collection' => ['AWAITING_COLLECTION', 'to_ship'],
            'in transit' => ['IN_TRANSIT', 'shipped'],
            'delivered' => ['DELIVERED', 'delivered'],
            'completed' => ['COMPLETED', 'completed'],
            'cancelled' => ['CANCELLED', 'cancelled'],
            'unknown is flagged' => ['SOMETHING_NEW', 'unknown'],
        ];
    }

    public function test_an_order_split_into_several_packages_is_flagged_for_the_warehouse(): void
    {
        $split = $this->tiktokOrder('SPLIT1', 'AWAITING_COLLECTION', [
            'packages' => [['id' => 'PKG-1'], ['id' => 'PKG-2']],
        ]);
        $split['line_items'][0]['tracking_number'] = 'JX111';
        $split['line_items'][1]['tracking_number'] = 'JX222';
        $single = $this->tiktokOrder('ONE1', 'AWAITING_COLLECTION');
        $single['line_items'][0]['tracking_number'] = 'JX333';
        $single['line_items'][1]['tracking_number'] = 'JX333';

        $splitOrder = TiktokShopOrderMapper::toOrder($split);

        $this->assertSame('JX111', $splitOrder->trackingNumber);
        $this->assertStringContainsString('2 paket', (string) $splitOrder->notice);
        $this->assertStringContainsString('JX222', (string) $splitOrder->notice);
        $this->assertNull(TiktokShopOrderMapper::toOrder($single)->notice);
    }

    #[DataProvider('statuses')]
    public function test_tiktok_statuses_map_to_paketpas_statuses(string $tiktok, string $expected): void
    {
        $this->assertSame($expected, TiktokShopOrderMapper::status($tiktok));
    }

    public function test_listings_expand_skus_skip_deleted_products_and_remember_the_warehouse(): void
    {
        $account = $this->tiktokAccount(settings: ['warehouse_id' => null]);
        $this->tiktok('/product/products/search', ['next_page_token' => 'p2', 'products' => [
            ['id' => '1729001', 'title' => 'Kaos', 'status' => 'ACTIVATE', 'skus' => [
                ['id' => 'S1', 'seller_sku' => 'KAOS-H', 'price' => ['sale_price' => '50000'], 'inventory' => [['warehouse_id' => 'WH-77', 'quantity' => 4]], 'sales_attributes' => [['value_name' => 'Hitam'], ['value_name' => 'M']]],
                ['id' => 'S2', 'seller_sku' => '', 'price' => ['sale_price' => '52000'], 'inventory' => [['warehouse_id' => 'WH-77', 'quantity' => 0]]],
            ]],
            ['id' => '1729002', 'title' => 'Lama', 'status' => 'DELETED', 'skus' => [['id' => 'S9']]],
        ]]);

        $page = $this->driver->fetchListings($account);

        $this->assertSame('p2', $page->nextCursor);
        $this->assertCount(2, $page->listings);
        $this->assertSame(['1729001', 'S1', 'KAOS-H', 'Hitam, M', '50000.00', 4], [
            $page->listings[0]->externalProductId, $page->listings[0]->externalVariantId, $page->listings[0]->externalSku,
            $page->listings[0]->variantName, $page->listings[0]->price, $page->listings[0]->stock,
        ]);
        $this->assertNull($page->listings[1]->externalSku);
        $this->assertSame('WH-77', ChannelAccount::find($account->id)->setting('warehouse_id'));
        $this->assertSame(['status' => 'ALL'], $this->tiktokCalls('/product/products/search')[0]->data());
    }

    public function test_stock_is_pushed_once_per_product_with_all_its_skus_and_failures_per_sku(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/product/products/P1/inventory/update', []);
        $this->tiktok('/product/products/P2/inventory/update', ['errors' => [['code' => 1, 'message' => 'SKU terkunci', 'detail' => ['sku_id' => 'S22']]]]);

        $results = $this->driver->pushStock($account, [
            new StockUpdate(10, 'P1', 'S11', 5),
            new StockUpdate(11, 'P2', 'S21', 7),
            new StockUpdate(12, 'P2', 'S22', -3),
        ]);

        $this->assertCount(1, $this->tiktokCalls('/product/products/P1/inventory/update'));
        $calls = $this->tiktokCalls('/product/products/P2/inventory/update');
        $this->assertCount(1, $calls);
        $this->assertSame(['skus' => [
            ['id' => 'S21', 'inventory' => [['warehouse_id' => 'WH-1', 'quantity' => 7]]],
            ['id' => 'S22', 'inventory' => [['warehouse_id' => 'WH-1', 'quantity' => 0]]],
        ]], $calls[0]->data());

        $this->assertTrue($results[10]->ok);
        $this->assertTrue($results[11]->ok);
        $this->assertFalse($results[12]->ok);
        $this->assertStringContainsString('SKU terkunci', $results[12]->error);
    }

    public function test_prices_are_pushed_once_per_product_with_currency_and_failures_per_sku(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/product/products/P1/prices/update', []);
        $this->tiktok('/product/products/P2/prices/update', ['errors' => [['code' => 1, 'message' => 'Harga ditolak', 'detail' => ['sku_id' => 'S22']]]]);

        $results = $this->driver->pushPrices($account, [
            new PriceUpdate(10, 'P1', 'S11', '15000', 'IDR'),
            new PriceUpdate(11, 'P2', 'S21', '27500', 'IDR'),
            new PriceUpdate(12, 'P2', 'S22', '30000', 'IDR'),
        ]);

        $this->assertCount(1, $this->tiktokCalls('/product/products/P1/prices/update'));
        $calls = $this->tiktokCalls('/product/products/P2/prices/update');
        $this->assertCount(1, $calls);
        $this->assertSame(['skus' => [
            ['id' => 'S21', 'price' => ['amount' => '27500', 'currency' => 'IDR']],
            ['id' => 'S22', 'price' => ['amount' => '30000', 'currency' => 'IDR']],
        ]], $calls[0]->data());

        $this->assertTrue($results[10]->ok);
        $this->assertTrue($results[11]->ok);
        $this->assertFalse($results[12]->ok);
        $this->assertStringContainsString('Harga ditolak', $results[12]->error);
    }

    public function test_a_rejected_price_product_fails_only_its_own_listings(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/product/products/P1/prices/update', ['code' => 12019100, 'message' => 'produk dibekukan']);
        $this->tiktok('/product/products/P2/prices/update', []);

        $results = $this->driver->pushPrices($account, [new PriceUpdate(1, 'P1', 'S1', '100', 'IDR'), new PriceUpdate(2, 'P2', 'S2', '100', 'IDR')]);

        $this->assertFalse($results[1]->ok);
        $this->assertTrue($results[2]->ok);
    }

    public function test_a_rejected_product_fails_only_its_own_listings(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/product/products/P1/inventory/update', ['code' => 12019100, 'message' => 'produk dibekukan']);
        $this->tiktok('/product/products/P2/inventory/update', []);

        $results = $this->driver->pushStock($account, [new StockUpdate(1, 'P1', 'S1', 1), new StockUpdate(2, 'P1', 'S2', 1), new StockUpdate(3, 'P2', 'S3', 1)]);

        $this->assertFalse($results[1]->ok);
        $this->assertFalse($results[2]->ok);
        $this->assertTrue($results[3]->ok);
    }

    public function test_a_rate_limit_while_pushing_stops_the_batch(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/product/products/P1/inventory/update', ['code' => 36009004, 'message' => 'limit']);

        $this->expectException(ChannelRateLimited::class);

        try {
            $this->driver->pushStock($account, [new StockUpdate(1, 'P1', 'S1', 1), new StockUpdate(2, 'P2', 'S2', 1)]);
        } finally {
            $this->assertSame([], $this->tiktokCalls('/product/products/P2/inventory/update'));
        }
    }

    public function test_the_default_sales_warehouse_is_looked_up_once_when_unknown(): void
    {
        $account = $this->tiktokAccount(settings: ['warehouse_id' => null]);
        $this->tiktok('/logistics/warehouses', ['warehouses' => [
            ['id' => 'WH-RETUR', 'type' => 'RETURN_WAREHOUSE', 'is_default' => true],
            ['id' => 'WH-2', 'type' => 'SALES_WAREHOUSE', 'is_default' => false],
            ['id' => 'WH-3', 'type' => 'SALES_WAREHOUSE', 'is_default' => true],
        ]]);
        $this->tiktok('/product/products/P1/inventory/update', []);

        $this->driver->pushStock($account, [new StockUpdate(1, 'P1', 'S1', 2)]);
        $this->driver->pushStock(ChannelAccount::find($account->id), [new StockUpdate(1, 'P1', 'S1', 3)]);

        $this->assertCount(1, $this->tiktokCalls('/logistics/warehouses'));
        $this->assertSame('WH-3', $this->tiktokCalls('/product/products/P1/inventory/update')[0]->data()['skus'][0]['inventory'][0]['warehouse_id']);
    }

    public function test_an_expiring_token_is_refreshed_for_every_shop_of_the_same_authorization(): void
    {
        $account = $this->tiktokAccount('7495000001', expiresAt: now()->addMinutes(2), settings: ['open_id' => 'OPEN-X']);
        $sibling = $this->tiktokAccount('7495000002', expiresAt: now()->addMinutes(2), settings: ['open_id' => 'OPEN-X']);
        $other = $this->tiktokAccount('7495000003', expiresAt: now()->addMinutes(2), settings: ['open_id' => 'OPEN-Y']);
        $this->tiktok('auth.tiktok-shops.com/api/v2/token/refresh', [
            'access_token' => 'TT-AT-BARU', 'refresh_token' => 'TT-RT-BARU',
            'access_token_expire_in' => now()->addDays(7)->getTimestamp(), 'refresh_token_expire_in' => now()->addDays(60)->getTimestamp(),
        ]);
        $this->tiktok('/order/orders', ['orders' => []]);

        $this->driver->get($account, '/order/orders', ['ids' => 'X']);

        $refresh = $this->tiktokCalls('auth.tiktok-shops.com/api/v2/token/refresh')[0];
        $this->assertSame('TT-RT-7495000001-rahasia', $this->query($refresh)['refresh_token']);
        $this->assertSame(['TT-AT-BARU'], $this->tiktokCalls('/order/orders')[0]->header('x-tts-access-token'));

        $this->assertSame('TT-RT-BARU', ChannelAccount::find($account->id)->credential('refresh_token'));
        // Toko lain dalam otorisasi yang sama ikut memakai token baru (refresh token lama sudah hangus).
        $this->assertSame('TT-RT-BARU', ChannelAccount::find($sibling->id)->credential('refresh_token'));
        $this->assertTrue(ChannelAccount::find($sibling->id)->access_token_expires_at->gt(now()->addDays(6)));
        $this->assertSame('TT-RT-7495000003-rahasia', ChannelAccount::find($other->id)->credential('refresh_token'));
    }

    public function test_siblings_in_another_tenant_are_never_touched(): void
    {
        $account = $this->tiktokAccount('7495000001', expiresAt: now()->addMinutes(2), settings: ['open_id' => 'OPEN-X']);
        $tenantB = $this->makeTenant('klien-b');
        $foreign = $this->as($tenantB, fn () => $this->tiktokAccount('7495000009', expiresAt: now()->addMinutes(2), settings: ['open_id' => 'OPEN-X']));
        $this->tiktok('auth.tiktok-shops.com/api/v2/token/refresh', ['access_token' => 'TT-AT-BARU', 'refresh_token' => 'TT-RT-BARU']);
        $this->tiktok('/order/orders', ['orders' => []]);

        $this->driver->get($account, '/order/orders');

        $this->assertSame('TT-RT-7495000009-rahasia', $this->as($tenantB, fn () => ChannelAccount::find($foreign->id)->credential('refresh_token')));
    }

    public function test_a_rejected_token_is_refreshed_and_the_call_retried_once(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/order/orders', ['code' => 105002, 'message' => 'expired'], ['orders' => [['id' => 'OK']]]);
        $this->tiktok('auth.tiktok-shops.com/api/v2/token/refresh', ['access_token' => 'TT-AT-BARU', 'refresh_token' => 'TT-RT-BARU']);

        $this->assertSame('OK', $this->driver->get($account, '/order/orders')['orders'][0]['id']);
        $this->assertCount(1, $this->tiktokCalls('auth.tiktok-shops.com/api/v2/token/refresh'));
        $this->assertSame(['TT-AT-BARU'], $this->tiktokCalls('/order/orders')[1]->header('x-tts-access-token'));
    }

    public function test_a_token_rejected_twice_means_the_shop_must_reconnect(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/order/orders', ['code' => 105002, 'message' => 'expired']);
        $this->tiktok('auth.tiktok-shops.com/api/v2/token/refresh', ['access_token' => 'TT-AT-BARU', 'refresh_token' => 'TT-RT-BARU']);

        $this->expectException(ChannelAuthExpired::class);

        try {
            $this->driver->get($account, '/order/orders');
        } finally {
            $this->assertCount(2, $this->tiktokCalls('/order/orders'));
        }
    }

    public function test_a_refused_refresh_token_marks_the_shop_expired(): void
    {
        $account = $this->tiktokAccount(expiresAt: now()->subMinute());
        $this->tiktok('auth.tiktok-shops.com/api/v2/token/refresh', ['code' => 36004009, 'message' => 'refresh token invalid']);

        try {
            $this->driver->get($account, '/order/orders');
            $this->fail('Seharusnya gagal.');
        } catch (ChannelAuthExpired) {
        }

        $this->assertSame(ChannelAccount::STATUS_EXPIRED, ChannelAccount::find($account->id)->status);
        $this->assertSame([], $this->tiktokCalls('/order/orders'));
    }

    public function test_token_expiry_timestamps_are_capped_and_durations_are_understood(): void
    {
        $this->freezeSecond();
        $set = TiktokShopDriver::credentialsFrom(['access_token' => 'a', 'refresh_token' => 'r', 'access_token_expire_in' => 4_102_444_800 * 2, 'refresh_token_expire_in' => 3600]);

        $this->assertSame(2037, $set->accessTokenExpiresAt->year);
        $this->assertSame(now()->addHour()->getTimestamp(), $set->refreshTokenExpiresAt->getTimestamp());
    }

    public function test_calls_without_a_shop_cipher_ask_for_reconnection_without_calling_tiktok(): void
    {
        $account = $this->tiktokAccount(settings: ['shop_cipher' => null]);

        $this->expectException(ChannelAuthExpired::class);

        try {
            $this->driver->get($account, '/order/orders');
        } finally {
            $this->assertSame([], $this->tiktokCalls());
        }
    }
}
