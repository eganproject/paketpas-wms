<?php

namespace Tests\Feature\Channels\Shopee;

use App\Channels\Exceptions\ChannelAuthExpired;
use App\Channels\Exceptions\ChannelBudgetExhausted;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Channels\Exceptions\ChannelRateLimited;
use App\Channels\Shopee\Exceptions\ShopeeRequestRejected;
use App\Channels\Shopee\Exceptions\ShopeeTemporaryError;
use App\Channels\Shopee\Exceptions\ShopeeTokenRejected;
use App\Channels\Shopee\ShopeeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Tanda tangan, klasifikasi galat, dan rem panggilan klien Shopee. */
class ShopeeClientTest extends TestCase
{
    use InteractsWithShopee;
    use RefreshDatabase;

    private ShopeeClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShopee();
        $this->client = app(ShopeeClient::class);
    }

    public function test_shop_calls_are_signed_with_the_partner_key_over_partner_path_time_token_and_shop(): void
    {
        $this->freezeSecond();
        $this->shopee('/api/v2/order/get_order_detail', ['response' => ['order_list' => []]]);

        $this->client->shopGet('700001', 'AT-rahasia', '/api/v2/order/get_order_detail', ['order_sn_list' => 'A']);

        $request = $this->shopeeCalls()[0];
        $query = $this->query($request);
        $timestamp = now()->getTimestamp();

        $this->assertStringStartsWith('https://partner.shopeemobile.com/api/v2/order/get_order_detail?', $request->url());
        $this->assertSame((string) self::PARTNER_ID, $query['partner_id']);
        $this->assertSame('700001', $query['shop_id']);
        $this->assertSame((string) $timestamp, $query['timestamp']);
        $this->assertSame(
            hash_hmac('sha256', self::PARTNER_ID.'/api/v2/order/get_order_detail'.$timestamp.'AT-rahasia700001', self::PARTNER_KEY),
            $query['sign'],
        );
    }

    public function test_public_calls_are_signed_without_token_and_shop(): void
    {
        $this->freezeSecond();
        $this->shopee('/api/v2/auth/token/get', ['access_token' => 'a', 'refresh_token' => 'r']);

        $this->client->publicPost('/api/v2/auth/token/get', ['code' => 'c']);

        $query = $this->query($this->shopeeCalls()[0]);
        $this->assertSame(hash_hmac('sha256', self::PARTNER_ID.'/api/v2/auth/token/get'.now()->getTimestamp(), self::PARTNER_KEY), $query['sign']);
        $this->assertArrayNotHasKey('access_token', $query);
    }

    public function test_sandbox_environment_uses_the_sandbox_host(): void
    {
        config(['shopee.environment' => 'sandbox']);

        $this->assertSame('sandbox', $this->client->environment());
        $this->assertStringContainsString('sandbox', $this->client->host());
    }

    public function test_missing_partner_credentials_fail_permanently_without_any_request(): void
    {
        config(['shopee.partner_key' => null]);

        try {
            $this->client->shopGet('700001', 'AT', '/api/v2/shop/get_shop_info');
            $this->fail('Seharusnya gagal.');
        } catch (ChannelPermanentError $e) {
            $this->assertStringContainsString('SHOPEE_PARTNER_KEY', $e->getMessage());
        }

        $this->assertSame([], $this->shopeeCalls());
    }

    /** @return array<string, array{0: int, 1: array, 2: class-string}> */
    public static function errors(): array
    {
        return [
            'rate limit' => [200, ['error' => 'error_rate_limit', 'message' => 'too fast'], ChannelRateLimited::class],
            'http 429' => [429, [], ChannelRateLimited::class],
            'token' => [200, ['error' => 'invalid_acceess_token', 'message' => 'invalid'], ShopeeTokenRejected::class],
            'auth' => [200, ['error' => 'error_auth', 'message' => 'no auth'], ChannelAuthExpired::class],
            'http 403' => [403, [], ChannelAuthExpired::class],
            'server' => [200, ['error' => 'error_server', 'message' => 'oops'], ShopeeTemporaryError::class],
            'http 503' => [503, [], ShopeeTemporaryError::class],
            'param' => [200, ['error' => 'error_param', 'message' => 'bad'], ShopeeRequestRejected::class],
        ];
    }

    #[DataProvider('errors')]
    public function test_shopee_errors_are_classified(int $status, array $body, string $expected): void
    {
        $this->shopee('/api/v2/shop/get_shop_info', Http::response($body, $status, ['Retry-After' => '30']));

        try {
            $this->client->shopGet('700001', 'AT', '/api/v2/shop/get_shop_info');
            $this->fail('Seharusnya gagal.');
        } catch (\Throwable $e) {
            $this->assertInstanceOf($expected, $e);

            if ($e instanceof ChannelRateLimited) {
                $this->assertSame(30, $e->retryAfterSeconds);
            }
        }
    }

    public function test_connection_failures_never_carry_the_url_with_the_token(): void
    {
        $this->shopee('/api/v2/shop/get_shop_info', fn () => throw new ConnectionException('cURL error for https://partner.shopeemobile.com/api/v2/shop/get_shop_info?access_token=AT-RAHASIA'));

        try {
            $this->client->shopGet('700001', 'AT-RAHASIA', '/api/v2/shop/get_shop_info');
            $this->fail('Seharusnya gagal.');
        } catch (ShopeeTemporaryError $e) {
            $this->assertStringNotContainsString('AT-RAHASIA', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    public function test_the_per_shop_call_cap_defers_instead_of_hammering_shopee(): void
    {
        config(['shopee.calls_per_minute' => 3]);
        $this->shopee('/api/v2/shop/get_shop_info', ['shop_name' => 'x']);

        for ($i = 0; $i < 3; $i++) {
            $this->client->shopGet('700001', 'AT', '/api/v2/shop/get_shop_info');
        }

        try {
            $this->client->shopGet('700001', 'AT', '/api/v2/shop/get_shop_info');
            $this->fail('Seharusnya ditunda.');
        } catch (ChannelBudgetExhausted $e) {
            $this->assertGreaterThan(0, $e->retryAfterSeconds);
        }

        // Toko lain punya jatah sendiri.
        $this->client->shopGet('700002', 'AT', '/api/v2/shop/get_shop_info');
        $this->assertCount(4, $this->shopeeCalls());
    }
}
