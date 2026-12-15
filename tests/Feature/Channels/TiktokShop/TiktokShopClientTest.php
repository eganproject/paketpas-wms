<?php

namespace Tests\Feature\Channels\TiktokShop;

use App\Channels\Exceptions\ChannelAuthExpired;
use App\Channels\Exceptions\ChannelBudgetExhausted;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Channels\Exceptions\ChannelRateLimited;
use App\Channels\TiktokShop\Exceptions\TiktokShopRequestRejected;
use App\Channels\TiktokShop\Exceptions\TiktokShopTemporaryError;
use App\Channels\TiktokShop\Exceptions\TiktokShopTokenRejected;
use App\Channels\TiktokShop\TiktokShopClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Klien TikTok Shop: tanda tangan, versi, klasifikasi galat, rem panggilan. */
class TiktokShopClientTest extends TestCase
{
    use InteractsWithTiktokShop;
    use RefreshDatabase;

    private TiktokShopClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTiktokShop();
        $this->client = app(TiktokShopClient::class);
    }

    public function test_shop_calls_are_versioned_signed_and_carry_the_token_only_in_the_header(): void
    {
        $this->freezeSecond();
        $this->tiktok('/order/orders/search', ['orders' => []]);

        $this->client->request('POST', '/order/orders/search', 'TOKEN-rahasia', 'CIPHER-1', ['page_size' => 50], ['update_time_ge' => 1], '7495000001');

        $call = $this->tiktokCalls('/order/orders/search')[0];
        $this->assertSame('/order/202309/orders/search', parse_url($call->url(), PHP_URL_PATH));
        $this->assertSame(['TOKEN-rahasia'], $call->header('x-tts-access-token'));
        $this->assertStringNotContainsString('TOKEN-rahasia', $call->url());
        $this->assertStringNotContainsString(self::APP_SECRET, $call->url());

        $query = $this->query($call);
        $this->assertSame('CIPHER-1', $query['shop_cipher']);
        $this->assertSame(self::APP_KEY, $query['app_key']);

        // Algoritme TikTok: path + pasangan kunci-nilai terurut + isi, diapit rahasia, HMAC-SHA256.
        $params = $query;
        unset($params['sign']);
        ksort($params);
        $base = '/order/202309/orders/search'.implode('', array_map(fn ($k, $v) => $k.$v, array_keys($params), $params)).$call->body();
        $this->assertSame(hash_hmac('sha256', self::APP_SECRET.$base.self::APP_SECRET, self::APP_SECRET), $query['sign']);
    }

    public function test_paths_that_already_carry_a_version_are_left_alone(): void
    {
        $this->assertSame('/order/202309/orders', $this->client->versioned('/order/orders'));
        $this->assertSame('/order/202407/orders', $this->client->versioned('/order/202407/orders'));
        $this->assertSame('/authorization/202309/shops', $this->client->versioned('/authorization/shops'));
    }

    public function test_missing_app_credentials_fail_permanently_without_any_request(): void
    {
        config(['tiktok_shop.app_secret' => null]);

        try {
            $this->client->request('GET', '/order/orders', 'T', 'C');
            $this->fail('Harus gagal');
        } catch (ChannelPermanentError $e) {
            $this->assertStringContainsString('TIKTOK_SHOP_APP_SECRET', $e->getMessage());
        }

        $this->assertSame([], $this->tiktokCalls());
    }

    /** @return array<string, array{0: int, 1: array, 2: class-string}> */
    public static function failures(): array
    {
        return [
            'rate limit code' => [200, ['code' => 36009004, 'message' => 'too many'], ChannelRateLimited::class],
            'http 429' => [429, ['code' => 1, 'message' => 'slow down'], ChannelRateLimited::class],
            'expired token' => [200, ['code' => 105002, 'message' => 'expired'], TiktokShopTokenRejected::class],
            'missing scope' => [200, ['code' => 105005, 'message' => 'scope'], TiktokShopRequestRejected::class],
            'other auth error' => [200, ['code' => 105008, 'message' => 'auth'], ChannelAuthExpired::class],
            'shop revoked' => [200, ['code' => 36004004, 'message' => 'revoked'], ChannelAuthExpired::class],
            'server error' => [503, ['code' => 1, 'message' => 'down'], TiktokShopTemporaryError::class],
            'bad request' => [200, ['code' => 12052700, 'message' => 'param'], TiktokShopRequestRejected::class],
            'not json' => [502, ['halaman' => 'html'], TiktokShopTemporaryError::class],
        ];
    }

    #[DataProvider('failures')]
    public function test_tiktok_errors_are_classified(int $status, array $body, string $expected): void
    {
        $this->tiktok('/order/orders', Http::response($body, $status));

        $this->expectException($expected);
        $this->client->request('GET', '/order/orders', 'T', 'C');
    }

    public function test_connection_failures_never_carry_the_url_with_the_secret(): void
    {
        $this->tiktok('auth.tiktok-shops.com/api/v2/token/refresh', fn () => throw new ConnectionException('cURL error for https://auth.tiktok-shops.com/api/v2/token/refresh?app_secret='.self::APP_SECRET));

        try {
            $this->client->token('refresh_token', 'RT-rahasia');
            $this->fail('Harus gagal');
        } catch (TiktokShopTemporaryError $e) {
            $this->assertStringNotContainsString(self::APP_SECRET, $e->getMessage());
            $this->assertStringNotContainsString('RT-rahasia', $e->getMessage());
        }
    }

    public function test_the_per_shop_call_cap_defers_instead_of_hammering_tiktok(): void
    {
        config(['tiktok_shop.calls_per_minute' => 2]);
        $this->tiktok('/order/orders', ['orders' => []]);

        $this->client->request('GET', '/order/orders', 'T', 'C', shopId: 'S1');
        $this->client->request('GET', '/order/orders', 'T', 'C', shopId: 'S1');

        try {
            $this->client->request('GET', '/order/orders', 'T', 'C', shopId: 'S1');
            $this->fail('Harus ditunda');
        } catch (ChannelBudgetExhausted $e) {
            $this->assertGreaterThan(0, $e->retryAfterSeconds);
        }

        // Toko lain punya jatah sendiri.
        $this->client->request('GET', '/order/orders', 'T', 'C', shopId: 'S2');
        $this->assertCount(3, $this->tiktokCalls('/order/orders'));
    }

    public function test_webhook_signature_is_hmac_of_app_key_and_body(): void
    {
        $this->assertSame(hash_hmac('sha256', self::APP_KEY.'{"a":1}', self::APP_SECRET), $this->client->webhookSignature('{"a":1}'));
    }
}
