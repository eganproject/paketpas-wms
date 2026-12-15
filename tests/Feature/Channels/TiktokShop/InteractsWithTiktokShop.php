<?php

namespace Tests\Feature\Channels\TiktokShop;

use App\Channels\Data\CredentialSet;
use App\Models\ChannelAccount;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Semua tes TikTok Shop memakai kunci palsu dan Http::fake: tidak ada
 * permintaan ke TikTok asli (permintaan yang tidak dipalsukan ditolak).
 * Rute ditulis tanpa versi API, mis. '/order/orders/search'.
 */
trait InteractsWithTiktokShop
{
    protected const APP_KEY = 'appkeypalsu';

    protected const APP_SECRET = 'rahasia-app-palsu-untuk-tes';

    /** @var array<string, list<array|callable>> */
    protected array $tiktokRoutes = [];

    protected function setUpTiktokShop(): void
    {
        config([
            'tiktok_shop.app_key' => self::APP_KEY,
            'tiktok_shop.app_secret' => self::APP_SECRET,
            'tiktok_shop.service_id' => '7000000000000000001',
            'tiktok_shop.calls_per_minute' => 1000,
        ]);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $path = self::route($request);
            $queue = &$this->tiktokRoutes[$path];

            if (empty($queue)) {
                return Http::response(['code' => 40000000, 'message' => "Tidak dipalsukan: {$path}"], 404);
            }

            $next = count($queue) > 1 ? array_shift($queue) : $queue[0];
            $next = is_callable($next) ? $next($request) : $next;

            if ($next instanceof PromiseInterface) {
                return $next;
            }

            // Balasan tanpa "code" dibungkus seperti balasan sukses TikTok.
            return Http::response(is_array($next) && ! array_key_exists('code', $next) ? ['code' => 0, 'message' => 'Success', 'data' => $next] : $next);
        });
    }

    /** Path tanpa segmen versi (202309) untuk host API; host lain apa adanya. */
    protected static function route(Request $request): string
    {
        $url = parse_url($request->url());
        $path = (string) ($url['path'] ?? '/');

        if (($url['host'] ?? '') !== 'open-api.tiktokglobalshop.com') {
            return ($url['host'] ?? '').$path;
        }

        return (string) preg_replace('#^/([^/]+)/\d{6}/#', '/$1/', $path);
    }

    /** Balasan berurutan untuk satu path; balasan terakhir diulang. */
    protected function tiktok(string $path, mixed ...$responses): void
    {
        $this->tiktokRoutes[$path] = [...($this->tiktokRoutes[$path] ?? []), ...$responses];
    }

    protected function tiktokAccount(string $shopId = '7495000001', array $attributes = [], ?\DateTimeInterface $expiresAt = null, array $settings = []): ChannelAccount
    {
        $account = ChannelAccount::create($attributes + [
            'channel' => 'tiktok_shop',
            'external_shop_id' => $shopId,
            'name' => 'Toko TikTok '.$shopId,
            'settings' => $settings + ['shop_cipher' => 'CIPHER-'.$shopId, 'open_id' => 'OPEN-'.$shopId, 'warehouse_id' => 'WH-1'],
        ]);

        $account->storeCredentials(new CredentialSet([
            'access_token' => 'TT-AT-'.$shopId.'-rahasia',
            'refresh_token' => 'TT-RT-'.$shopId.'-rahasia',
        ], $expiresAt ?? now()->addDays(7), now()->addDays(30)));

        return $account->refresh();
    }

    /** @return list<Request> */
    protected function tiktokCalls(?string $path = null): array
    {
        return Http::recorded()
            ->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => $path === null || self::route($r) === $path)
            ->values()
            ->all();
    }

    protected function query(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    protected function webhookSignature(string $body, string $secret = self::APP_SECRET, string $appKey = self::APP_KEY): string
    {
        return hash_hmac('sha256', $appKey.$body, $secret);
    }

    protected function tiktokOrder(string $id, string $status = 'AWAITING_SHIPMENT', array $extra = []): array
    {
        return $extra + [
            'id' => $id,
            'status' => $status,
            'create_time' => now()->subHour()->getTimestamp(),
            'paid_time' => now()->subMinutes(50)->getTimestamp(),
            'update_time' => now()->getTimestamp(),
            'rts_sla_time' => now()->addDay()->getTimestamp(),
            'shipping_provider' => 'J&T Express',
            'payment' => ['currency' => 'IDR', 'sub_total' => '25000', 'shipping_fee' => '9000', 'total_amount' => '34000'],
            'recipient_address' => ['name' => 'Pembeli Rahasia', 'phone_number' => '0812xxxx', 'full_address' => 'Jalan Rahasia 1'],
            'packages' => [['id' => 'PKG-'.$id]],
            'line_items' => [
                ['id' => 'L1', 'product_id' => '1729001', 'sku_id' => '1729001-1', 'seller_sku' => 'SKU-A', 'product_name' => 'Barang A', 'sku_name' => 'Hitam', 'sale_price' => '12500', 'original_price' => '15000', 'display_status' => $status],
                ['id' => 'L2', 'product_id' => '1729001', 'sku_id' => '1729001-1', 'seller_sku' => 'SKU-A', 'product_name' => 'Barang A', 'sku_name' => 'Hitam', 'sale_price' => '12500', 'original_price' => '15000', 'display_status' => $status],
            ],
        ];
    }

    protected function tiktokReturn(string $id, array $extra = []): array
    {
        return $extra + [
            'return_id' => $id,
            'order_id' => 'ORD-'.$id,
            'return_status' => 'BUYER_SHIPPED_ITEM',
            'return_type' => 'RETURN_AND_REFUND',
            'return_reason_text' => 'Barang rusak saat diterima',
            'return_tracking_number' => 'RTR-'.$id,
            'refund_amount' => ['currency' => 'IDR', 'refund_total' => '25000'],
            'create_time' => now()->subDay()->getTimestamp(),
            'update_time' => now()->subHour()->getTimestamp(),
            'return_line_items' => [
                ['return_line_item_id' => '1', 'sku_id' => 'SKU-ID-55', 'seller_sku' => 'KAOS-HITAM', 'product_name' => 'Kaos'],
                ['return_line_item_id' => '2', 'sku_id' => 'SKU-ID-55', 'seller_sku' => 'KAOS-HITAM', 'product_name' => 'Kaos'],
            ],
        ];
    }
}
