<?php

namespace App\Channels\Shopee;

use App\Channels\ChannelCredentialRefresher;
use App\Channels\Contracts\ChannelDriver;
use App\Channels\Contracts\FetchesTrackingSeparately;
use App\Channels\Contracts\SupportsBulkLabels;
use App\Channels\Contracts\SupportsListingPublish;
use App\Channels\Contracts\SupportsOrderFinance;
use App\Channels\Contracts\SupportsPayouts;
use App\Channels\Contracts\SupportsPricePush;
use App\Channels\Contracts\SupportsReturns;
use App\Channels\Contracts\SupportsShipping;
use App\Channels\Data\ChannelOrderData;
use App\Channels\Data\ChannelReturnData;
use App\Channels\Data\CredentialSet;
use App\Channels\Data\LabelBatch;
use App\Channels\Data\ListingData;
use App\Channels\Data\ListingPage;
use App\Channels\Data\OrderFinanceData;
use App\Channels\Data\OrderPage;
use App\Channels\Data\PayoutLine;
use App\Channels\Data\PayoutPage;
use App\Channels\Data\PriceUpdate;
use App\Channels\Data\ProductDraft;
use App\Channels\Data\PublishRequest;
use App\Channels\Data\PublishResult;
use App\Channels\Data\RateLimitPolicy;
use App\Channels\Data\StockPushResult;
use App\Channels\Data\StockUpdate;
use App\Channels\Data\WebhookMessage;
use App\Channels\Exceptions\ChannelAuthExpired;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Channels\Shopee\Exceptions\ShopeeRequestRejected;
use App\Channels\Shopee\Exceptions\ShopeeTokenRejected;
use App\Models\ChannelAccount;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Driver Shopee Open Platform v2 untuk lapisan channel bersama.
 * Diporting dari Optima (repo wmsxshopee), dengan pola panggilan yang
 * lebih hemat; lihat docs/SHOPEE.md.
 */
class ShopeeDriver implements ChannelDriver, FetchesTrackingSeparately, SupportsBulkLabels, SupportsListingPublish, SupportsOrderFinance, SupportsPayouts, SupportsPricePush, SupportsReturns, SupportsShipping
{
    /** get_order_detail menerima maks 50 nomor pesanan per panggilan. */
    public const ORDER_PAGE_SIZE = 50;

    /** Satu jendela waktu get_order_list. Shopee membolehkan maks 15 hari. */
    public const ORDER_WINDOW_HOURS = 24;

    /** Item per halaman produk: tiap item bervariasi = 1 panggilan get_model_list. */
    public const LISTING_PAGE_SIZE = 20;

    public const ITEM_STATUSES = ['NORMAL', 'UNLIST'];

    /** update_stock: satu item, maks 50 model per panggilan. */
    public const MAX_MODELS = 50;

    /** Kode push Shopee (Push Mechanism). */
    public const PUSH_SHOP_DEAUTHORIZED = 2;

    public const PUSH_ORDER_STATUS = 3;

    public const PUSH_TRACKING_NUMBER = 4;

    public const PUSH_AUTHORIZATION_EXPIRING = 12;

    public function __construct(
        private readonly ShopeeClient $client,
        private readonly ChannelCredentialRefresher $refresher,
    ) {}

    public function channel(): string
    {
        return 'shopee';
    }

    public function rateLimits(): RateLimitPolicy
    {
        return new RateLimitPolicy((array) config('shopee.job_budget', []), 2);
    }

    public function client(): ShopeeClient
    {
        return $this->client;
    }

    // ---------------------------------------------------------------- pesanan

    /**
     * Pesanan yang berubah (update_time) sejak $since, satu halaman (≤ 50)
     * per panggilan: get_order_list + satu get_order_detail. Rentang dibagi
     * jendela 24 jam; setiap jendela yang selesai dilaporkan lewat
     * syncedUntil supaya tarikan besar bisa dilanjutkan, tidak diulang.
     *
     * Resi tidak diambil di sini (satu panggilan per pesanan, sumber utama
     * volume Optima); resi datang lewat push code 4 → fetchOrder().
     */
    public function fetchOrders(ChannelAccount $account, CarbonInterface $since, ?string $cursor = null): OrderPage
    {
        $state = $cursor !== null ? $this->decodeCursor($cursor) : [
            'from' => $since->getTimestamp(),
            'until' => now()->getTimestamp(),
            'c' => '',
        ];

        $from = (int) $state['from'];
        $until = (int) $state['until'];
        $to = min($from + self::ORDER_WINDOW_HOURS * 3600, $until);

        $page = $this->get($account, '/api/v2/order/get_order_list', [
            'time_range_field' => 'update_time',
            'time_from' => $from,
            'time_to' => $to,
            'page_size' => self::ORDER_PAGE_SIZE,
            'cursor' => (string) $state['c'],
            'response_optional_fields' => 'order_status',
        ])['response'] ?? [];

        $orderSns = array_values(array_unique(array_filter(array_map(
            fn ($row) => is_array($row) ? (string) ($row['order_sn'] ?? '') : '',
            $page['order_list'] ?? [],
        ))));

        $orders = array_map(fn (array $detail) => ShopeeOrderMapper::toOrder($detail), $this->details($account, $orderSns));
        $nextShopeeCursor = (string) ($page['next_cursor'] ?? '');

        if (! empty($page['more']) && $nextShopeeCursor !== '') {
            return new OrderPage($orders, $this->encodeCursor($from, $until, $nextShopeeCursor));
        }

        if ($to < $until) {
            // Jendela ini lengkap; lanjut jendela berikutnya.
            return new OrderPage($orders, $this->encodeCursor($to, $until, ''), CarbonImmutable::createFromTimestamp($to, date_default_timezone_get()));
        }

        return new OrderPage($orders, null, CarbonImmutable::createFromTimestamp($until, date_default_timezone_get()));
    }

    /**
     * Satu pesanan (dari webhook). Resi diambil sekali bila statusnya
     * biasanya sudah beresi: paling banyak 2 panggilan per push.
     */
    public function fetchOrder(ChannelAccount $account, string $externalOrderId): ?ChannelOrderData
    {
        $detail = $this->details($account, [$externalOrderId])[0] ?? null;

        if ($detail === null) {
            return null;
        }

        $tracking = in_array((string) ($detail['order_status'] ?? ''), ShopeeOrderMapper::HAS_TRACKING, true)
            ? $this->trackingNumber($account, $externalOrderId, ShopeeOrderMapper::packageNumber($detail))
            : null;

        return ShopeeOrderMapper::toOrder($detail, $tracking);
    }

    /**
     * get_order_list/get_order_detail tidak membawa resi; resi diminta lewat
     * fetchOrder() untuk pesanan berstatus ini yang belum beresi.
     *
     * @return list<string>
     */
    public function statusesWithTracking(): array
    {
        return ShopeeOrderMapper::HAS_TRACKING;
    }

    /** Nomor resi, atau null bila Shopee belum menerbitkannya. */
    public function trackingNumber(ChannelAccount $account, string $orderSn, ?string $packageNumber = null): ?string
    {
        try {
            $response = $this->withPackage($packageNumber, fn (array $package) => $this->get($account, '/api/v2/logistics/get_tracking_number', [
                'order_sn' => $orderSn,
                ...$package,
            ]))['response'] ?? [];
        } catch (ShopeeRequestRejected) {
            return null; // resi belum terbit
        }

        return filled($response['tracking_number'] ?? null) ? (string) $response['tracking_number'] : null;
    }

    /**
     * @param  list<string>  $orderSns
     * @return list<array<string, mixed>>
     */
    public function details(ChannelAccount $account, array $orderSns): array
    {
        $details = [];

        foreach (array_chunk(array_values($orderSns), self::ORDER_PAGE_SIZE) as $chunk) {
            $list = $this->get($account, '/api/v2/order/get_order_detail', [
                'order_sn_list' => implode(',', $chunk),
                'response_optional_fields' => ShopeeOrderMapper::DETAIL_FIELDS,
            ])['response']['order_list'] ?? [];

            foreach ($list as $detail) {
                if (is_array($detail) && filled($detail['order_sn'] ?? null)) {
                    $details[] = $detail;
                }
            }
        }

        return $details;
    }

    // ------------------------------------------------------------------ retur

    public function returnWindowDays(): int
    {
        return 15;
    }

    public function fetchReturns(ChannelAccount $account, CarbonInterface $from, CarbonInterface $to, ?string $cursor = null): array
    {
        $result = (new ShopeeReturns($this))->page($account, $from, $to, $pageNo = max(0, (int) $cursor));

        return ['returns' => $result['returns'], 'next' => $result['more'] ? (string) ($pageNo + 1) : null];
    }

    public function fetchReturn(ChannelAccount $account, string $returnId): ?ChannelReturnData
    {
        return (new ShopeeReturns($this))->detail($account, $returnId);
    }

    // ----------------------------------------------------------------- produk

    /**
     * Satu halaman produk (≤ 20 item): get_item_list, satu
     * get_item_base_info, lalu get_model_list untuk item bervariasi.
     * Kursor: "indeks status:offset".
     */
    public function fetchListings(ChannelAccount $account, ?string $cursor = null): ListingPage
    {
        [$statusIndex, $offset] = $cursor !== null && preg_match('/^(\d+):(\d+)$/', $cursor, $m)
            ? [(int) $m[1], (int) $m[2]]
            : [0, 0];

        if (! isset(self::ITEM_STATUSES[$statusIndex])) {
            return new ListingPage([]);
        }

        $page = $this->get($account, '/api/v2/product/get_item_list', [
            'offset' => $offset,
            'page_size' => self::LISTING_PAGE_SIZE,
            'item_status' => self::ITEM_STATUSES[$statusIndex],
        ])['response'] ?? [];

        $itemIds = array_values(array_unique(array_filter(array_map(
            fn ($row) => is_array($row) ? (int) ($row['item_id'] ?? 0) : 0,
            $page['item'] ?? [],
        ))));

        $listings = [];

        if ($itemIds !== []) {
            $items = $this->get($account, '/api/v2/product/get_item_base_info', [
                'item_id_list' => implode(',', $itemIds),
            ])['response']['item_list'] ?? [];

            foreach ($items as $item) {
                if (is_array($item) && isset($item['item_id'])) {
                    array_push($listings, ...$this->itemListings($account, $item));
                }
            }
        }

        $next = match (true) {
            ! empty($page['has_next_page']) => $statusIndex.':'.(int) ($page['next_offset'] ?? $offset + self::LISTING_PAGE_SIZE),
            isset(self::ITEM_STATUSES[$statusIndex + 1]) => ($statusIndex + 1).':0',
            default => null,
        };

        return new ListingPage($listings, $next);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return list<ListingData>
     */
    private function itemListings(ChannelAccount $account, array $item): array
    {
        $itemId = (string) $item['item_id'];
        $title = filled($item['item_name'] ?? null) ? mb_substr((string) $item['item_name'], 0, 255) : null;
        $status = filled($item['item_status'] ?? null) ? mb_substr((string) $item['item_status'], 0, 20) : null;
        $image = $item['image']['image_url_list'][0] ?? null;

        if (empty($item['has_model'])) {
            return [new ListingData(
                externalProductId: $itemId,
                externalSku: $this->sku($item['item_sku'] ?? null),
                title: $title,
                price: $this->price($item),
                stock: $this->stock($item),
                status: $status,
                imageUrl: $this->url($image),
            )];
        }

        $models = $this->get($account, '/api/v2/product/get_model_list', ['item_id' => (int) $itemId])['response'] ?? [];
        $tiers = $models['tier_variation'] ?? [];
        $listings = [];

        foreach ($models['model'] ?? [] as $model) {
            if (! is_array($model) || ! isset($model['model_id'])) {
                continue;
            }

            $listings[] = new ListingData(
                externalProductId: $itemId,
                externalVariantId: ShopeeOrderMapper::variantId($model['model_id']),
                externalSku: $this->sku($model['model_sku'] ?? null),
                title: $title,
                variantName: $this->modelName($model, $tiers),
                price: $this->price($model),
                stock: $this->stock($model),
                status: $status,
                imageUrl: $this->url($this->modelImage($model, $tiers) ?? $image),
            );
        }

        return $listings;
    }

    // ------------------------------------------------------------------- stok

    public function maxStockBatch(): int
    {
        return self::MAX_MODELS;
    }

    /**
     * Satu panggilan update_stock per item (maks 50 model). Penolakan per
     * item/model dikembalikan sebagai hasil gagal; batas laju dan token
     * dilempar ke lapisan channel.
     */
    public function pushStock(ChannelAccount $account, array $updates): array
    {
        $results = [];
        $byItem = [];

        foreach ($updates as $update) {
            $byItem[$update->externalProductId][] = $update;
        }

        foreach ($byItem as $itemId => $itemUpdates) {
            foreach (array_chunk($itemUpdates, self::MAX_MODELS) as $chunk) {
                $results += $this->pushItemStock($account, (string) $itemId, $chunk);
            }
        }

        return $results;
    }

    /**
     * @param  list<StockUpdate>  $updates
     * @return array<int, StockPushResult>
     */
    private function pushItemStock(ChannelAccount $account, string $itemId, array $updates): array
    {
        $stockList = array_map(fn (StockUpdate $u) => [
            'model_id' => (int) ($u->externalVariantId === '' ? 0 : $u->externalVariantId),
            'seller_stock' => [['stock' => max(0, $u->quantity)]],
        ], $updates);

        try {
            $response = $this->post($account, '/api/v2/product/update_stock', [
                'item_id' => (int) $itemId,
                'stock_list' => $stockList,
            ])['response'] ?? [];
        } catch (ShopeeRequestRejected $e) {
            $failed = StockPushResult::failed($e->getMessage());

            return array_combine(array_map(fn (StockUpdate $u) => $u->listingId, $updates), array_fill(0, count($updates), $failed));
        }

        $failures = [];

        foreach ($response['failure_list'] ?? [] as $failure) {
            if (is_array($failure)) {
                $failures[(int) ($failure['model_id'] ?? 0)] = (string) ($failure['failed_reason'] ?? 'Ditolak Shopee');
            }
        }

        $results = [];

        foreach ($updates as $update) {
            $modelId = (int) ($update->externalVariantId === '' ? 0 : $update->externalVariantId);
            $results[$update->listingId] = isset($failures[$modelId])
                ? StockPushResult::failed('Shopee: '.mb_substr($failures[$modelId], 0, 200))
                : StockPushResult::ok();
        }

        return $results;
    }

    // ------------------------------------------------------------------ harga

    public function maxPriceBatch(): int
    {
        return self::MAX_MODELS;
    }

    /**
     * product/update_price: satu item per panggilan, maks 50 model. Item
     * tanpa variasi memakai model_id 0. Penolakan per model dikembalikan
     * sebagai hasil gagal; batas laju dan token dilempar ke lapisan channel.
     */
    public function pushPrices(ChannelAccount $account, array $updates): array
    {
        $results = [];
        $byItem = [];

        foreach ($updates as $update) {
            $byItem[$update->externalProductId][] = $update;
        }

        foreach ($byItem as $itemId => $itemUpdates) {
            foreach (array_chunk($itemUpdates, self::MAX_MODELS) as $chunk) {
                $results += $this->pushItemPrices($account, (string) $itemId, $chunk);
            }
        }

        return $results;
    }

    /**
     * @param  list<PriceUpdate>  $updates
     * @return array<int, StockPushResult>
     */
    private function pushItemPrices(ChannelAccount $account, string $itemId, array $updates): array
    {
        $modelId = fn (PriceUpdate $u) => (int) ($u->externalVariantId === '' ? 0 : $u->externalVariantId);

        try {
            $response = $this->post($account, '/api/v2/product/update_price', [
                'item_id' => (int) $itemId,
                'price_list' => array_map(fn (PriceUpdate $u) => [
                    'model_id' => $modelId($u),
                    'original_price' => (float) $u->price,
                ], $updates),
            ])['response'] ?? [];
        } catch (ShopeeRequestRejected $e) {
            $failed = StockPushResult::failed($e->getMessage());

            return array_combine(array_map(fn (PriceUpdate $u) => $u->listingId, $updates), array_fill(0, count($updates), $failed));
        }

        $failures = [];

        foreach ($response['failure_list'] ?? [] as $failure) {
            if (is_array($failure)) {
                $failures[(int) ($failure['model_id'] ?? 0)] = (string) ($failure['failed_reason'] ?? 'Ditolak Shopee');
            }
        }

        $results = [];

        foreach ($updates as $update) {
            $results[$update->listingId] = isset($failures[$modelId($update)])
                ? StockPushResult::failed('Shopee: '.mb_substr($failures[$modelId($update)], 0, 200))
                : StockPushResult::ok();
        }

        return $results;
    }

    // ------------------------------------------------------------------ token

    public function refreshCredentials(ChannelAccount $account): CredentialSet
    {
        $refreshToken = $account->credential('refresh_token');

        if ($refreshToken === null) {
            throw new ChannelAuthExpired('Toko Shopee belum punya refresh token. Hubungkan ulang toko.');
        }

        try {
            $token = $this->client->publicPost('/api/v2/auth/access_token/get', [
                'refresh_token' => $refreshToken,
                'shop_id' => (int) $account->external_shop_id,
                'partner_id' => $this->client->partnerId(),
            ], $account->external_shop_id);
        } catch (ShopeeRequestRejected $e) {
            // Refresh token ditolak (sudah dipakai/kedaluwarsa): perlu otorisasi ulang.
            throw new ChannelAuthExpired($e->getMessage());
        }

        return self::credentialsFrom($token);
    }

    /** @param  array<string, mixed>  $token  balasan token/get atau access_token/get */
    public static function credentialsFrom(array $token): CredentialSet
    {
        if (blank($token['access_token'] ?? null) || blank($token['refresh_token'] ?? null)) {
            throw new ChannelPermanentError('Balasan token dari Shopee tidak lengkap.');
        }

        return new CredentialSet(
            ['access_token' => (string) $token['access_token'], 'refresh_token' => (string) $token['refresh_token']],
            now()->addSeconds(max(60, (int) ($token['expire_in'] ?? 14400))),
            // Shopee tidak mengirim umur refresh token; dokumentasinya 30 hari.
            now()->addDays(30),
        );
    }

    // ---------------------------------------------------------------- webhook

    /**
     * Header Authorization = HMAC-SHA256(kunci, URL terdaftar + "|" + isi).
     * Kunci: push key (menu Push Mechanism), lalu partner key (app lama).
     * URL dicoba http & https karena di belakang proxy skemanya bisa beda.
     */
    public function verifyWebhook(string $body, array $headers): bool
    {
        $signature = $this->header($headers, 'authorization');

        if ($signature === '' || $body === '') {
            return false;
        }

        $signature = strtolower(trim($signature));
        $keys = array_values(array_unique(array_filter([
            $this->client->credentials()->string('shopee.push_key'),
            $this->client->credentials()->string('shopee.partner_key'),
        ])));

        foreach ($keys as $key) {
            foreach ($this->webhookUrls() as $url) {
                if (hash_equals(hash_hmac('sha256', $url.'|'.$body, $key), $signature)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Hanya data yang perlu yang disimpan: kode, nomor pesanan, status,
     * resi. Tidak ada data pembeli di push Shopee yang disimpan.
     */
    public function parseWebhook(string $body, array $headers): WebhookMessage
    {
        $payload = json_decode($body, true);

        if (! is_array($payload)) {
            throw new ChannelPermanentError('Isi push Shopee tidak dikenal.');
        }

        $code = (int) ($payload['code'] ?? 0);
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $shopId = (string) ($payload['shop_id'] ?? $data['shop_id'] ?? '');
        $orderSn = (string) ($data['ordersn'] ?? $data['order_sn'] ?? '');

        $eventType = match ($code) {
            self::PUSH_ORDER_STATUS, self::PUSH_TRACKING_NUMBER => $orderSn !== '' ? WebhookMessage::TYPE_ORDER : 'ignored',
            self::PUSH_SHOP_DEAUTHORIZED => WebhookMessage::TYPE_SHOP_DEAUTHORIZED,
            self::PUSH_AUTHORIZATION_EXPIRING => 'authorization_expiring',
            default => 'shopee_'.$code,
        };

        return new WebhookMessage(
            externalShopId: $shopId,
            eventType: $eventType,
            payload: array_filter([
                'code' => $code,
                'order_sn' => $orderSn ?: null,
                'status' => isset($data['status']) ? mb_substr((string) $data['status'], 0, 40) : null,
                'tracking_no' => isset($data['tracking_no']) ? mb_substr((string) $data['tracking_no'], 0, 100) : null,
                'update_time' => isset($data['update_time']) ? (int) $data['update_time'] : null,
            ], fn ($v) => $v !== null),
            externalOrderId: $eventType === WebhookMessage::TYPE_ORDER ? $orderSn : null,
            environment: $this->client->environment(),
        );
    }

    /** @return list<string> */
    public function webhookUrls(): array
    {
        $url = (string) (config('shopee.webhook_url') ?: route('channels.webhook', ['channel' => 'shopee']));

        return array_values(array_unique([
            $url,
            (string) preg_replace('#^http://#', 'https://', $url),
            (string) preg_replace('#^https://#', 'http://', $url),
        ]));
    }

    // ------------------------------------------------------------- pengiriman
    // Belum diuji di sandbox: hanya dipanggil bila CHANNEL_SHIPPING_ENABLED.

    public function arrangeShipment(ChannelAccount $account, string $externalOrderId, string $method): ?string
    {
        $detail = $this->details($account, [$externalOrderId])[0] ?? throw new ChannelPermanentError("Pesanan {$externalOrderId} tidak ditemukan di Shopee.");
        $package = ShopeeOrderMapper::packageNumber($detail);
        $logistics = new ShopeeLogistics($this);
        $options = $logistics->shippingOptions($account, $externalOrderId, $package);
        $available = array_values(array_intersect(['dropoff', 'pickup'], $options['methods']));

        if ($available === []) {
            // Kurir non-integrasi butuh resi yang diketik penjual.
            throw new ChannelPermanentError('Pesanan ini memakai kurir non-integrasi. Atur kirim di Seller Center.');
        }

        $method = in_array($method, $available, true) ? $method : $available[0];
        $details = [];

        if ($method === 'pickup') {
            $address = $options['pickup_addresses'][0] ?? null;
            $slot = $address['time_slots'][0] ?? null;

            if ($address === null || $slot === null) {
                throw new ChannelPermanentError('Shopee belum menawarkan jadwal jemput. Pilih antar sendiri atau atur di Seller Center.');
            }

            $details = ['address_id' => $address['address_id'], 'pickup_time_id' => $slot['pickup_time_id']];
        } elseif (($options['dropoff_branches'][0]['branch_id'] ?? 0) > 0) {
            $details = ['branch_id' => $options['dropoff_branches'][0]['branch_id']];
        }

        $logistics->shipOrder($account, $externalOrderId, $method, $details, $package);

        return $this->trackingNumber($account, $externalOrderId, $package);
    }

    public function shippingLabel(ChannelAccount $account, string $externalOrderId): ?string
    {
        $detail = $this->details($account, [$externalOrderId])[0] ?? throw new ChannelPermanentError("Pesanan {$externalOrderId} tidak ditemukan di Shopee.");
        $result = (new ShopeeLogistics($this))->labels($account, [[
            'order_sn' => $externalOrderId,
            'package_number' => ShopeeOrderMapper::packageNumber($detail),
        ]]);

        if (isset($result['failed'][$externalOrderId])) {
            throw new ChannelPermanentError('Shopee menolak membuat label: '.$result['failed'][$externalOrderId]);
        }

        return $result['pdfs'][0] ?? null;
    }

    /**
     * Label banyak pesanan: satu panggilan detail per 50 pesanan (nomor
     * paket), lalu satu dokumen per 50 pesanan.
     */
    public function shippingLabels(ChannelAccount $account, array $externalOrderIds): LabelBatch
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $externalOrderIds))));

        if ($ids === []) {
            return new LabelBatch;
        }

        $details = collect($this->details($account, $ids))->keyBy(fn (array $detail) => (string) $detail['order_sn']);
        $orders = [];
        $failed = [];

        foreach ($ids as $id) {
            $detail = $details->get($id);

            if ($detail === null) {
                $failed[$id] = 'Pesanan tidak ditemukan di Shopee.';

                continue;
            }

            $orders[] = ['order_sn' => $id, 'package_number' => ShopeeOrderMapper::packageNumber($detail)];
        }

        $result = $orders === [] ? ['files' => [], 'pending' => [], 'failed' => []] : (new ShopeeLogistics($this))->labels($account, $orders);

        return new LabelBatch($result['files'], $result['pending'], $failed + $result['failed']);
    }

    // ---------------------------------------------------------------- keuangan

    public function fetchOrderFinance(ChannelAccount $account, string $externalOrderId): ?OrderFinanceData
    {
        $response = $this->get($account, ShopeeFinance::PATH, ['order_sn' => $externalOrderId])['response'] ?? null;

        return is_array($response) ? ShopeeFinance::map($response) : null;
    }

    // ------------------------------------------------ salin & terbitkan produk

    public function listings(): ShopeeListings
    {
        return new ShopeeListings($this);
    }

    public function categories(ChannelAccount $account): array
    {
        return $this->listings()->categories($account);
    }

    public function categoryAttributes(ChannelAccount $account, string $categoryId): array
    {
        return $this->listings()->categoryAttributes($account, $categoryId);
    }

    public function productDetail(ChannelAccount $account, string $externalProductId): ProductDraft
    {
        return $this->listings()->productDetail($account, $externalProductId);
    }

    public function uploadImage(ChannelAccount $account, string $contents, string $filename): string
    {
        return $this->listings()->uploadImage($account, $contents, $filename);
    }

    public function createProduct(ChannelAccount $account, PublishRequest $request): PublishResult
    {
        return $this->listings()->createProduct($account, $request);
    }

    public function updateProduct(ChannelAccount $account, string $externalProductId, PublishRequest $request): void
    {
        $this->listings()->updateProduct($account, $externalProductId, $request);
    }

    public function listingLimits(): array
    {
        return ShopeeListings::LIMITS + ['description_html' => false];
    }

    // ------------------------------------------------------- dana pencairan

    public function payoutWindowDays(): int
    {
        return 14;
    }

    /**
     * payment/get_escrow_list: escrow yang sudah dilepas ke saldo penjual
     * per pesanan, berdasarkan waktu lepas (maks 15 hari per panggilan).
     * Kursor = nomor halaman berikutnya. Belum diuji ke API sungguhan.
     */
    public function fetchPayouts(ChannelAccount $account, CarbonInterface $from, CarbonInterface $to, ?string $cursor = null): PayoutPage
    {
        $page = max(1, (int) ($cursor ?? 1));
        $response = $this->get($account, '/api/v2/payment/get_escrow_list', [
            'release_time_from' => $from->getTimestamp(),
            'release_time_to' => $to->getTimestamp(),
            'page_size' => 100,
            'page_no' => $page,
        ])['response'] ?? [];

        $lines = [];

        foreach ($response['escrow_list'] ?? [] as $row) {
            if (! is_array($row) || blank($row['order_sn'] ?? null) || ! is_numeric($row['payout_amount'] ?? null)) {
                continue;
            }

            $lines[] = new PayoutLine(
                (string) $row['order_sn'],
                number_format((float) $row['payout_amount'], 2, '.', ''),
                is_numeric($row['escrow_release_time'] ?? null) ? CarbonImmutable::createFromTimestamp((int) $row['escrow_release_time']) : null,
                'escrow',
            );
        }

        return new PayoutPage($lines, ! empty($response['more']) ? (string) ($page + 1) : null);
    }

    // -------------------------------------------------------- panggilan toko

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function get(ChannelAccount $account, string $path, array $query = []): array
    {
        return $this->withToken($account, fn (string $token) => $this->client->shopGet($account->external_shop_id, $token, $path, $query));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function post(ChannelAccount $account, string $path, array $body = []): array
    {
        return $this->withToken($account, fn (string $token) => $this->client->shopPost($account->external_shop_id, $token, $path, $body));
    }

    /** @param  array<string, mixed>  $body */
    public function download(ChannelAccount $account, string $path, array $body = []): string
    {
        return $this->withToken($account, fn (string $token) => $this->client->shopDownload($account->external_shop_id, $token, $path, $body));
    }

    /**
     * Jalankan panggilan dengan package_number; bila Shopee menolak karena
     * pesanan tidak dipecah, ulangi sekali tanpa nomor paket.
     *
     * @template T
     *
     * @param  callable(array<string, string>): T  $call
     * @return T
     */
    public function withPackage(?string $packageNumber, callable $call): mixed
    {
        $package = filled($packageNumber) ? ['package_number' => (string) $packageNumber] : [];

        try {
            return $call($package);
        } catch (ShopeeRequestRejected $e) {
            // Kode galat Shopee memang salah eja: "..._not_need_pacakge_number".
            if ($package === [] || ! preg_match('/not_need_pa\w*_number/i', (string) $e->shopeeError().' '.$e->getMessage())) {
                throw $e;
            }

            return $call([]);
        }
    }

    /**
     * Token segar sebelum memanggil; bila Shopee tetap menolak token,
     * perbarui sekali (dengan kunci per toko) lalu ulangi satu kali.
     *
     * @template T
     *
     * @param  callable(string): T  $call
     * @return T
     */
    private function withToken(ChannelAccount $account, callable $call): mixed
    {
        $expiresAt = $account->access_token_expires_at;

        if ($expiresAt === null || $expiresAt->lte(now()->addMinutes(5))) {
            $this->refresher->refreshIfExpiring($account, 5);
        }

        $token = $account->credential('access_token') ?? throw new ChannelAuthExpired('Toko Shopee belum punya access token. Hubungkan ulang toko.');

        try {
            return $call($token);
        } catch (ShopeeTokenRejected) {
            $this->refresher->refreshAfterRejection($account, $token);

            try {
                return $call((string) $account->credential('access_token'));
            } catch (ShopeeTokenRejected $e) {
                throw new ChannelAuthExpired($e->getMessage());
            }
        }
    }

    // ------------------------------------------------------------- pembantu

    private function encodeCursor(int $from, int $until, string $shopeeCursor): string
    {
        return rtrim(strtr(base64_encode(json_encode(['from' => $from, 'until' => $until, 'c' => $shopeeCursor])), '+/', '-_'), '=');
    }

    /** @return array{from: int, until: int, c: string} */
    private function decodeCursor(string $cursor): array
    {
        $data = json_decode((string) base64_decode(strtr($cursor, '-_', '+/')), true);

        if (! is_array($data) || ! isset($data['from'], $data['until'])) {
            throw new ChannelPermanentError('Kursor pesanan Shopee tidak sah.');
        }

        return ['from' => (int) $data['from'], 'until' => (int) $data['until'], 'c' => (string) ($data['c'] ?? '')];
    }

    private function header(array $headers, string $name): string
    {
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === $name) {
                $value = is_array($value) ? ($value[0] ?? '') : $value;

                return is_string($value) ? $value : '';
            }
        }

        return '';
    }

    private function sku(mixed $sku): ?string
    {
        $sku = trim((string) $sku);

        return $sku === '' ? null : mb_substr($sku, 0, 100);
    }

    /** @param  array<string, mixed>  $priced */
    private function price(array $priced): ?string
    {
        $price = $priced['price_info'][0]['current_price'] ?? $priced['price_info'][0]['original_price'] ?? null;

        return is_numeric($price) ? number_format((float) $price, 2, '.', '') : null;
    }

    /** @param  array<string, mixed>  $priced */
    private function stock(array $priced): ?int
    {
        $stock = $priced['stock_info_v2']['summary_info']['total_available_stock']
            ?? (isset($priced['stock_info_v2']['seller_stock']) ? array_sum(array_column($priced['stock_info_v2']['seller_stock'], 'stock')) : null);

        return is_numeric($stock) ? (int) $stock : null;
    }

    private function url(mixed $url): ?string
    {
        $url = (string) $url;

        return str_starts_with($url, 'https://') ? mb_substr($url, 0, 500) : null;
    }

    /**
     * @param  array<string, mixed>  $model
     * @param  list<array<string, mixed>>  $tiers
     */
    private function modelImage(array $model, array $tiers): ?string
    {
        foreach ($model['tier_index'] ?? [] as $tier => $index) {
            if (filled($url = $tiers[$tier]['option_list'][$index]['image']['image_url'] ?? null)) {
                return (string) $url;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $model
     * @param  list<array<string, mixed>>  $tiers
     */
    private function modelName(array $model, array $tiers): ?string
    {
        if (filled($model['model_name'] ?? null)) {
            return mb_substr((string) $model['model_name'], 0, 255);
        }

        $parts = [];

        foreach ($model['tier_index'] ?? [] as $tier => $index) {
            $parts[] = $tiers[$tier]['option_list'][$index]['option'] ?? null;
        }

        return mb_substr(implode(', ', array_filter($parts)), 0, 255) ?: null;
    }
}
