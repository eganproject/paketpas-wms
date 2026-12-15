<?php

namespace Tests\Feature\Channels\Shopee;

use App\Channels\Data\CredentialSet;
use App\Models\ChannelAccount;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Semua tes Shopee memakai kunci palsu dan Http::fake: tidak ada
 * permintaan ke Shopee asli (permintaan yang tidak dipalsukan ditolak).
 */
trait InteractsWithShopee
{
    protected const PARTNER_ID = 100001;

    protected const PARTNER_KEY = 'kunci-partner-palsu-untuk-tes';

    protected const PUSH_KEY = 'kunci-push-palsu-untuk-tes';

    protected const WEBHOOK_URL = 'https://paketpas.test/api/webhooks/channels/shopee';

    /** @var array<string, list<array|callable>> */
    protected array $shopeeRoutes = [];

    protected function setUpShopee(): void
    {
        config([
            'shopee.environment' => 'live',
            'shopee.partner_id' => self::PARTNER_ID,
            'shopee.partner_key' => self::PARTNER_KEY,
            'shopee.push_key' => self::PUSH_KEY,
            'shopee.webhook_url' => self::WEBHOOK_URL,
            'shopee.calls_per_minute' => 1000,
            'shopee.document_poll_ms' => 0,
        ]);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $queue = &$this->shopeeRoutes[$path];

            if (empty($queue)) {
                return Http::response(['error' => 'error_not_faked', 'message' => "Tidak dipalsukan: {$path}"], 404);
            }

            $next = count($queue) > 1 ? array_shift($queue) : $queue[0];
            $next = is_callable($next) ? $next($request) : $next;

            return $next instanceof PromiseInterface ? $next : Http::response($next);
        });
    }

    /** Balasan berurutan untuk satu path; balasan terakhir diulang. */
    protected function shopee(string $path, mixed ...$responses): void
    {
        $this->shopeeRoutes[$path] = [...($this->shopeeRoutes[$path] ?? []), ...$responses];
    }

    protected function shopeeAccount(string $shopId = '700001', array $attributes = [], ?\DateTimeInterface $expiresAt = null): ChannelAccount
    {
        $account = ChannelAccount::create($attributes + [
            'channel' => 'shopee',
            'external_shop_id' => $shopId,
            'name' => 'Toko '.$shopId,
        ]);

        $account->storeCredentials(new CredentialSet([
            'access_token' => 'AT-'.$shopId.'-rahasia',
            'refresh_token' => 'RT-'.$shopId.'-rahasia',
        ], $expiresAt ?? now()->addHours(4), now()->addDays(30)));

        return $account->refresh();
    }

    /** @return list<Request> */
    protected function shopeeCalls(?string $path = null): array
    {
        return Http::recorded()
            ->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => $path === null || parse_url($r->url(), PHP_URL_PATH) === $path)
            ->values()
            ->all();
    }

    protected function query(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    protected function pushSignature(string $body, string $key = self::PUSH_KEY, string $url = self::WEBHOOK_URL): string
    {
        return hash_hmac('sha256', $url.'|'.$body, $key);
    }

    protected function orderDetail(string $sn, string $status = 'READY_TO_SHIP', array $extra = []): array
    {
        return $extra + [
            'order_sn' => $sn,
            'order_status' => $status,
            'buyer_username' => 'pembeli_'.$sn,
            'total_amount' => 25000,
            'shipping_carrier' => 'SPX Standard',
            'create_time' => now()->subHour()->getTimestamp(),
            'pay_time' => now()->subMinutes(50)->getTimestamp(),
            'update_time' => now()->getTimestamp(),
            'item_list' => [[
                'item_id' => 9001,
                'model_id' => 0,
                'item_sku' => 'SKU-A',
                'model_sku' => '',
                'item_name' => 'Barang A',
                'model_quantity_purchased' => 2,
                'model_discounted_price' => 12500,
                'model_original_price' => 15000,
                'order_item_id' => 1,
            ]],
        ];
    }
}
