<?php

namespace App\Channels\TiktokShop;

use App\Channels\ChannelCredentialRefresher;
use App\Channels\Contracts\ChannelDriver;
use App\Channels\Contracts\SharesCredentials;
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
use App\Channels\TiktokShop\Exceptions\TiktokShopRequestRejected;
use App\Channels\TiktokShop\Exceptions\TiktokShopTokenRejected;
use App\Models\ChannelAccount;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Driver TikTok Shop (Partner API 202309) untuk lapisan channel bersama.
 * Diporting dari Optima (repo wmsxshopee); lihat docs/TIKTOK_SHOP.md.
 *
 * Disimpan di channel_accounts.settings (bukan rahasia): shop_cipher (wajib
 * di setiap panggilan toko), open_id (pengenal otorisasi; toko dengan
 * open_id sama berbagi token), warehouse_id (gudang TikTok tujuan stok).
 */
class TiktokShopDriver implements ChannelDriver, SharesCredentials, SupportsBulkLabels, SupportsListingPublish, SupportsOrderFinance, SupportsPayouts, SupportsPricePush, SupportsReturns, SupportsShipping
{
    /** Pesanan per halaman /orders/search (TikTok maks 100). */
    public const ORDER_PAGE_SIZE = 50;

    /** Satu jendela waktu pencarian pesanan; tiap jendela selesai = titik lanjut. */
    public const ORDER_WINDOW_HOURS = 24;

    /** GET /orders?ids= menerima maks 50 nomor. */
    public const ORDER_IDS_PER_CALL = 50;

    /** Produk per halaman /products/search (TikTok maks 100), sudah beserta SKU-nya. */
    public const LISTING_PAGE_SIZE = 50;

    /** Produk yang tidak ikut ditarik. */
    public const SKIPPED_PRODUCT_STATUSES = ['DELETED'];

    /** Satu panggilan inventory/update per produk; dibatasi per kiriman. */
    public const MAX_STOCK_BATCH = 50;

    /** Jenis webhook TikTok. */
    public const WEBHOOK_ORDER_STATUS = 1;

    public const WEBHOOK_REVERSE_STATUS = 2;

    public const WEBHOOK_PACKAGE_UPDATE = 4;

    public const WEBHOOK_SELLER_DEAUTHORIZED = 6;

    public const WEBHOOK_AUTHORIZATION_EXPIRING = 7;

    public const WEBHOOK_CANCELLATION_STATUS = 11;

    public const WEBHOOK_RETURN_STATUS = 12;

    public const ORDER_WEBHOOKS = [self::WEBHOOK_ORDER_STATUS, self::WEBHOOK_PACKAGE_UPDATE, self::WEBHOOK_CANCELLATION_STATUS];

    public const RETURN_WEBHOOKS = [self::WEBHOOK_REVERSE_STATUS, self::WEBHOOK_RETURN_STATUS];

    public function __construct(
        private readonly TiktokShopClient $client,
        private readonly ChannelCredentialRefresher $refresher,
    ) {}

    public function channel(): string
    {
        return 'tiktok_shop';
    }

    public function rateLimits(): RateLimitPolicy
    {
        return new RateLimitPolicy((array) config('tiktok_shop.job_budget', []), 2);
    }

    public function client(): TiktokShopClient
    {
        return $this->client;
    }

    public function credentialGroup(ChannelAccount $account): ?string
    {
        $openId = $account->setting('open_id');

        return filled($openId) ? (string) $openId : null;
    }

    // ---------------------------------------------------------------- pesanan

    /**
     * Pesanan yang berubah (update_time) sejak $since: satu halaman ≤ 50
     * pesanan lengkap per panggilan (/orders/search sudah membawa isi
     * pesanan, tidak perlu panggilan detail). Rentang dibagi jendela 24 jam;
     * jendela yang selesai dilaporkan lewat syncedUntil. Pesanan yang
     * dikirim gudang TikTok sendiri dilewati.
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

        $page = $this->post($account, '/order/orders/search', [
            'update_time_ge' => $from,
            'update_time_lt' => $to,
        ], array_filter([
            'page_size' => self::ORDER_PAGE_SIZE,
            'sort_field' => 'update_time',
            'sort_order' => 'ASC',
            'page_token' => $state['c'] ?: null,
        ]));

        $orders = $this->orders($page['orders'] ?? []);
        $token = (string) ($page['next_page_token'] ?? '');

        if ($token !== '' && ($page['orders'] ?? []) !== []) {
            return new OrderPage($orders, $this->encodeCursor($from, $until, $token));
        }

        if ($to < $until) {
            return new OrderPage($orders, $this->encodeCursor($to, $until, ''), CarbonImmutable::createFromTimestamp($to, date_default_timezone_get()));
        }

        return new OrderPage($orders, null, CarbonImmutable::createFromTimestamp($until, date_default_timezone_get()));
    }

    /** Satu pesanan (dari webhook): satu panggilan, resi sudah ikut. */
    public function fetchOrder(ChannelAccount $account, string $externalOrderId): ?ChannelOrderData
    {
        return $this->orders($this->details($account, [$externalOrderId]))[0] ?? null;
    }

    /**
     * Isi mentah pesanan, ≤ 50 nomor per panggilan.
     *
     * @param  list<string>  $orderIds
     * @return list<array<string, mixed>>
     */
    public function details(ChannelAccount $account, array $orderIds): array
    {
        $details = [];

        foreach (array_chunk(array_values(array_unique($orderIds)), self::ORDER_IDS_PER_CALL) as $chunk) {
            foreach ($this->get($account, '/order/orders', ['ids' => implode(',', $chunk)])['orders'] ?? [] as $detail) {
                if (is_array($detail) && filled($detail['id'] ?? null)) {
                    $details[] = $detail;
                }
            }
        }

        return $details;
    }

    /**
     * @return list<ChannelOrderData>
     */
    private function orders(mixed $rows): array
    {
        $orders = [];

        foreach (is_array($rows) ? $rows : [] as $detail) {
            if (is_array($detail) && filled($detail['id'] ?? null) && ! TiktokShopOrderMapper::fulfilledByTiktok($detail)) {
                $orders[] = TiktokShopOrderMapper::toOrder($detail);
            }
        }

        return $orders;
    }

    // ------------------------------------------------------------------ retur

    public function returnWindowDays(): int
    {
        return 15;
    }

    public function fetchReturns(ChannelAccount $account, CarbonInterface $from, CarbonInterface $to, ?string $cursor = null): array
    {
        return (new TiktokShopReturns($this))->page($account, $from, $to, $cursor);
    }

    public function fetchReturn(ChannelAccount $account, string $returnId): ?ChannelReturnData
    {
        return (new TiktokShopReturns($this))->detail($account, $returnId);
    }

    // ----------------------------------------------------------------- produk

    /**
     * Satu halaman produk beserta semua SKU-nya: satu panggilan
     * /products/search per 50 produk. Kursor = page_token TikTok.
     */
    public function fetchListings(ChannelAccount $account, ?string $cursor = null): ListingPage
    {
        $page = $this->post($account, '/product/products/search', ['status' => 'ALL'], array_filter([
            'page_size' => self::LISTING_PAGE_SIZE,
            'page_token' => $cursor,
        ]));

        $listings = [];
        $warehouse = null;

        foreach ($page['products'] ?? [] as $product) {
            if (! is_array($product) || blank($product['id'] ?? null)) {
                continue;
            }

            $status = (string) ($product['status'] ?? '');

            if (in_array($status, self::SKIPPED_PRODUCT_STATUSES, true)) {
                continue;
            }

            foreach ($product['skus'] ?? [] as $sku) {
                if (! is_array($sku) || blank($sku['id'] ?? null)) {
                    continue;
                }

                $warehouse ??= filled($sku['inventory'][0]['warehouse_id'] ?? null) ? (string) $sku['inventory'][0]['warehouse_id'] : null;
                $listings[] = $this->listing($product, $sku, $status);
            }
        }

        // Gudang TikTok tujuan kirim stok diambil dari SKU bila belum diketahui.
        if ($warehouse !== null && blank($account->setting('warehouse_id'))) {
            $this->remember($account, ['warehouse_id' => $warehouse]);
        }

        $token = (string) ($page['next_page_token'] ?? '');

        return new ListingPage($listings, $token !== '' && ($page['products'] ?? []) !== [] ? $token : null);
    }

    /**
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>  $sku
     */
    private function listing(array $product, array $sku, string $status): ListingData
    {
        $price = $sku['price']['sale_price'] ?? $sku['price']['tax_exclusive_price'] ?? null;
        $stock = isset($sku['inventory']) && is_array($sku['inventory'])
            ? array_sum(array_map(fn ($row) => (int) ($row['quantity'] ?? 0), $sku['inventory']))
            : null;
        $sellerSku = trim((string) ($sku['seller_sku'] ?? ''));

        return new ListingData(
            externalProductId: (string) $product['id'],
            externalVariantId: (string) $sku['id'],
            externalSku: $sellerSku === '' ? null : mb_substr($sellerSku, 0, 100),
            title: filled($product['title'] ?? null) ? mb_substr((string) $product['title'], 0, 255) : null,
            variantName: self::skuName($sku),
            price: is_numeric($price) ? number_format((float) $price, 2, '.', '') : null,
            stock: $stock,
            status: $status !== '' ? mb_substr($status, 0, 20) : null,
        );
    }

    /**
     * Nama variasi dari sales_attributes, mis. "Hitam, M".
     *
     * @param  array<string, mixed>  $sku
     */
    public static function skuName(array $sku): ?string
    {
        if (filled($sku['sku_name'] ?? null)) {
            return mb_substr((string) $sku['sku_name'], 0, 255);
        }

        $values = array_filter(array_map(fn ($attribute) => is_array($attribute) ? ($attribute['value_name'] ?? null) : null, $sku['sales_attributes'] ?? []));

        return $values === [] ? null : mb_substr(implode(', ', $values), 0, 255);
    }

    // ------------------------------------------------------------------- stok

    public function maxStockBatch(): int
    {
        return self::MAX_STOCK_BATCH;
    }

    /**
     * Satu panggilan inventory/update per produk, semua SKU produk itu
     * sekaligus, ke gudang TikTok toko. Penolakan per produk/SKU
     * dikembalikan sebagai hasil gagal; batas laju dan token dilempar ke
     * lapisan channel.
     */
    public function pushStock(ChannelAccount $account, array $updates): array
    {
        if ($updates === []) {
            return [];
        }

        $warehouseId = $this->warehouseId($account);
        $byProduct = [];

        foreach ($updates as $update) {
            $byProduct[$update->externalProductId][] = $update;
        }

        $results = [];

        foreach ($byProduct as $productId => $productUpdates) {
            $results += $this->pushProductStock($account, (string) $productId, $productUpdates, $warehouseId);
        }

        return $results;
    }

    /**
     * @param  list<StockUpdate>  $updates
     * @return array<int, StockPushResult>
     */
    private function pushProductStock(ChannelAccount $account, string $productId, array $updates, ?string $warehouseId): array
    {
        $body = ['skus' => array_map(fn (StockUpdate $u) => [
            'id' => $u->externalVariantId,
            'inventory' => [array_filter([
                'warehouse_id' => $warehouseId,
                'quantity' => max(0, $u->quantity),
            ], fn ($v) => $v !== null)],
        ], $updates)];

        try {
            $response = $this->post($account, '/product/products/'.rawurlencode($productId).'/inventory/update', $body);
        } catch (TiktokShopRequestRejected $e) {
            $failed = StockPushResult::failed($e->getMessage());

            return array_combine(array_map(fn (StockUpdate $u) => $u->listingId, $updates), array_fill(0, count($updates), $failed));
        }

        $failures = [];

        foreach ($response['errors'] ?? [] as $error) {
            if (is_array($error) && filled($skuId = $error['detail']['sku_id'] ?? $error['sku_id'] ?? null)) {
                $failures[(string) $skuId] = (string) ($error['message'] ?? 'Ditolak TikTok Shop');
            }
        }

        $results = [];

        foreach ($updates as $update) {
            $results[$update->listingId] = isset($failures[$update->externalVariantId])
                ? StockPushResult::failed('TikTok Shop: '.mb_substr($failures[$update->externalVariantId], 0, 200))
                : StockPushResult::ok();
        }

        return $results;
    }

    // ------------------------------------------------------------------ harga

    public function maxPriceBatch(): int
    {
        return self::MAX_STOCK_BATCH;
    }

    /**
     * Satu panggilan prices/update per produk, semua SKU produk itu
     * sekaligus. Penolakan per produk/SKU dikembalikan sebagai hasil gagal.
     */
    public function pushPrices(ChannelAccount $account, array $updates): array
    {
        $byProduct = [];

        foreach ($updates as $update) {
            $byProduct[$update->externalProductId][] = $update;
        }

        $results = [];

        foreach ($byProduct as $productId => $productUpdates) {
            $results += $this->pushProductPrices($account, (string) $productId, $productUpdates);
        }

        return $results;
    }

    /**
     * @param  list<PriceUpdate>  $updates
     * @return array<int, StockPushResult>
     */
    private function pushProductPrices(ChannelAccount $account, string $productId, array $updates): array
    {
        $body = ['skus' => array_map(fn (PriceUpdate $u) => [
            'id' => $u->externalVariantId,
            'price' => ['amount' => $u->price, 'currency' => $u->currency],
        ], $updates)];

        try {
            $response = $this->post($account, '/product/products/'.rawurlencode($productId).'/prices/update', $body);
        } catch (TiktokShopRequestRejected $e) {
            $failed = StockPushResult::failed($e->getMessage());

            return array_combine(array_map(fn (PriceUpdate $u) => $u->listingId, $updates), array_fill(0, count($updates), $failed));
        }

        $failures = [];

        foreach ($response['errors'] ?? [] as $error) {
            if (is_array($error) && filled($skuId = $error['detail']['sku_id'] ?? $error['sku_id'] ?? null)) {
                $failures[(string) $skuId] = (string) ($error['message'] ?? 'Ditolak TikTok Shop');
            }
        }

        $results = [];

        foreach ($updates as $update) {
            $results[$update->listingId] = isset($failures[$update->externalVariantId])
                ? StockPushResult::failed('TikTok Shop: '.mb_substr($failures[$update->externalVariantId], 0, 200))
                : StockPushResult::ok();
        }

        return $results;
    }

    /**
     * Gudang penjualan TikTok toko: yang tersimpan, atau gudang bawaan dari
     * /logistics/warehouses (sekali, lalu disimpan).
     */
    public function warehouseId(ChannelAccount $account): ?string
    {
        if (filled($id = $account->setting('warehouse_id'))) {
            return (string) $id;
        }

        $warehouses = array_values(array_filter(
            $this->get($account, '/logistics/warehouses')['warehouses'] ?? [],
            fn ($w) => is_array($w) && ($w['type'] ?? 'SALES_WAREHOUSE') === 'SALES_WAREHOUSE' && filled($w['id'] ?? null),
        ));

        $default = array_values(array_filter($warehouses, fn ($w) => ! empty($w['is_default'])))[0] ?? $warehouses[0] ?? null;

        if ($default === null) {
            return null;
        }

        $this->remember($account, ['warehouse_id' => (string) $default['id']]);

        return (string) $default['id'];
    }

    // ------------------------------------------------------------------ token

    public function refreshCredentials(ChannelAccount $account): CredentialSet
    {
        $refreshToken = $account->credential('refresh_token');

        if ($refreshToken === null) {
            throw new ChannelAuthExpired('Toko TikTok Shop belum punya refresh token. Hubungkan ulang toko.');
        }

        try {
            $token = $this->client->token('refresh_token', $refreshToken, $account->external_shop_id);
        } catch (TiktokShopRequestRejected $e) {
            // Refresh token tidak berlaku lagi: perlu otorisasi ulang.
            throw new ChannelAuthExpired($e->getMessage());
        }

        return self::credentialsFrom($token);
    }

    /** @param  array<string, mixed>  $token  isi "data" token/get atau token/refresh */
    public static function credentialsFrom(array $token): CredentialSet
    {
        if (blank($token['access_token'] ?? null) || blank($token['refresh_token'] ?? null)) {
            throw new ChannelPermanentError('Balasan token dari TikTok Shop tidak lengkap.');
        }

        return new CredentialSet(
            ['access_token' => (string) $token['access_token'], 'refresh_token' => (string) $token['refresh_token']],
            self::expiry($token['access_token_expire_in'] ?? null, now()->addDays(7)),
            self::expiry($token['refresh_token_expire_in'] ?? null, now()->addDays(30)),
        );
    }

    /**
     * TikTok mengirim masa berlaku sebagai unix timestamp (kadang ± 100 tahun
     * untuk otorisasi tanpa batas); dijaga juga bila yang datang durasi.
     */
    private static function expiry(mixed $value, CarbonInterface $fallback): CarbonInterface
    {
        if (! is_numeric($value) || (int) $value <= 0) {
            return $fallback;
        }

        $expiry = (int) $value < 1_000_000_000
            ? now()->addSeconds((int) $value)
            : CarbonImmutable::createFromTimestamp((int) $value, date_default_timezone_get());

        return $expiry->min(CarbonImmutable::create(2037, 12, 31, 0, 0, 0, date_default_timezone_get()));
    }

    // ---------------------------------------------------------------- webhook

    /** Header Authorization = hex HMAC-SHA256(app_secret, app_key + isi). */
    public function verifyWebhook(string $body, array $headers): bool
    {
        $signature = strtolower(trim($this->header($headers, 'authorization')));

        if ($signature === '' || $body === '' || ! $this->client->isConfigured()) {
            return false;
        }

        return hash_equals($this->client->webhookSignature($body), $signature);
    }

    /**
     * Hanya data yang perlu yang disimpan: jenis, nomor pesanan/retur,
     * status, waktu. Tidak ada data pembeli.
     */
    public function parseWebhook(string $body, array $headers): WebhookMessage
    {
        $payload = json_decode($body, true);

        if (! is_array($payload)) {
            throw new ChannelPermanentError('Isi webhook TikTok Shop tidak dikenal.');
        }

        $type = (int) ($payload['type'] ?? 0);
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $orderId = (string) ($data['order_id'] ?? '');
        $returnId = (string) ($data['return_id'] ?? $data['reverse_order_id'] ?? '');

        $eventType = match (true) {
            in_array($type, self::ORDER_WEBHOOKS, true) => $orderId !== '' ? WebhookMessage::TYPE_ORDER : 'ignored',
            in_array($type, self::RETURN_WEBHOOKS, true) => $returnId !== '' ? WebhookMessage::TYPE_RETURN : 'ignored',
            $type === self::WEBHOOK_SELLER_DEAUTHORIZED => WebhookMessage::TYPE_SHOP_DEAUTHORIZED,
            $type === self::WEBHOOK_AUTHORIZATION_EXPIRING => 'authorization_expiring',
            default => 'tiktok_'.$type,
        };

        $clip = fn ($value, int $length) => isset($value) && is_scalar($value) ? mb_substr((string) $value, 0, $length) : null;

        return new WebhookMessage(
            externalShopId: (string) ($payload['shop_id'] ?? ''),
            eventType: $eventType,
            payload: array_filter([
                'type' => $type,
                'order_id' => $clip($orderId ?: null, 40),
                'order_status' => $clip($data['order_status'] ?? null, 40),
                'return_id' => $clip($returnId ?: null, 40),
                'return_status' => $clip($data['return_status'] ?? null, 60),
                'update_time' => isset($data['update_time']) && is_numeric($data['update_time']) ? (int) $data['update_time'] : null,
            ], fn ($v) => $v !== null),
            externalOrderId: $eventType === WebhookMessage::TYPE_ORDER ? $orderId : null,
            environment: 'live',
        );
    }

    // ------------------------------------------------------------- pengiriman
    // Belum diuji di sandbox: hanya dipanggil bila CHANNEL_SHIPPING_ENABLED.

    public function arrangeShipment(ChannelAccount $account, string $externalOrderId, string $method): ?string
    {
        $logistics = new TiktokShopLogistics($this);
        $package = $logistics->packageId($account, $externalOrderId)
            ?? throw new ChannelPermanentError("Paket untuk pesanan {$externalOrderId} belum ada di TikTok Shop.");
        $options = $logistics->shippingOptions($account, $package);

        if ($options['methods'] === []) {
            throw new ChannelPermanentError('TikTok Shop belum menawarkan cara serah terima. Atur kirim di Seller Center.');
        }

        $method = in_array($method, $options['methods'], true) ? $method : $options['methods'][0];
        $slot = $method === 'pickup' ? ($options['pickup_slots'][0] ?? null) : null;

        if ($method === 'pickup' && $slot === null) {
            throw new ChannelPermanentError('TikTok Shop belum menawarkan jadwal jemput. Pilih antar sendiri atau atur di Seller Center.');
        }

        $logistics->shipPackage($account, $package, $method, $slot);

        return $logistics->trackingNumber($account, $package);
    }

    public function shippingLabel(ChannelAccount $account, string $externalOrderId): ?string
    {
        $logistics = new TiktokShopLogistics($this);
        $package = $logistics->packageId($account, $externalOrderId)
            ?? throw new ChannelPermanentError("Paket untuk pesanan {$externalOrderId} belum ada di TikTok Shop.");
        $result = $logistics->labels($account, [$package]);

        if (isset($result['failed'][$package])) {
            throw new ChannelPermanentError('TikTok Shop menolak membuat label: '.$result['failed'][$package]);
        }

        return $result['pdfs'][$package] ?? null;
    }

    /**
     * Label banyak pesanan: satu panggilan detail per 50 pesanan (nomor
     * paket), lalu dokumen dan unduhan PDF paralel. Satu berkas per pesanan.
     */
    public function shippingLabels(ChannelAccount $account, array $externalOrderIds): LabelBatch
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $externalOrderIds))));

        if ($ids === []) {
            return new LabelBatch;
        }

        $packages = [];
        $failed = [];

        foreach ($this->details($account, $ids) as $detail) {
            $package = TiktokShopOrderMapper::packageId($detail);

            if ($package !== null) {
                $packages[(string) $detail['id']] = $package;
            }
        }

        foreach ($ids as $id) {
            if (! isset($packages[$id])) {
                $failed[$id] = 'Paket pesanan ini belum ada di TikTok Shop.';
            }
        }

        $result = (new TiktokShopLogistics($this))->labels($account, array_values($packages));
        $files = [];
        $pending = [];

        foreach ($packages as $orderId => $package) {
            match (true) {
                isset($result['pdfs'][$package]) => $files[] = ['orders' => [(string) $orderId], 'pdf' => $result['pdfs'][$package]],
                isset($result['failed'][$package]) => $failed[(string) $orderId] = $result['failed'][$package],
                default => $pending[] = (string) $orderId,
            };
        }

        return new LabelBatch($files, $pending, $failed);
    }

    // ------------------------------------------------ salin & terbitkan produk

    public function listings(): TiktokShopListings
    {
        return new TiktokShopListings($this);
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
        return TiktokShopListings::LIMITS + ['description_html' => true];
    }

    // ------------------------------------------------------- dana pencairan

    public function payoutWindowDays(): int
    {
        return 14;
    }

    /**
     * Finance API 202309: daftar statement (penyelesaian dana) menurut waktu
     * statement, lalu transaksi per statement untuk dana per pesanan.
     * Kursor = page_token daftar statement. Belum diuji ke API sungguhan.
     */
    public function fetchPayouts(ChannelAccount $account, CarbonInterface $from, CarbonInterface $to, ?string $cursor = null): PayoutPage
    {
        $page = $this->get($account, '/finance/statements', array_filter([
            'statement_time_ge' => $from->getTimestamp(),
            'statement_time_lt' => $to->getTimestamp(),
            'page_size' => 20,
            'sort_field' => 'statement_time',
            'page_token' => $cursor,
        ], fn ($v) => $v !== null));

        $lines = [];

        foreach ($page['statements'] ?? [] as $statement) {
            if (! is_array($statement) || blank($statement['id'] ?? null)) {
                continue;
            }

            if (strtoupper((string) ($statement['payment_status'] ?? 'PAID')) === 'FAILED') {
                continue;
            }

            $releasedAt = is_numeric($statement['statement_time'] ?? null) ? CarbonImmutable::createFromTimestamp((int) $statement['statement_time']) : null;
            $token = null;

            for ($i = 0; $i < 20; $i++) {
                $tx = $this->get($account, '/finance/statements/'.rawurlencode((string) $statement['id']).'/statement_transactions', array_filter([
                    'page_size' => 100,
                    'sort_field' => 'order_create_time',
                    'page_token' => $token,
                ], fn ($v) => $v !== null));

                foreach ($tx['statement_transactions'] ?? [] as $row) {
                    if (is_array($row) && filled($row['order_id'] ?? null) && is_numeric($row['settlement_amount'] ?? null)) {
                        $lines[] = new PayoutLine(
                            (string) $row['order_id'],
                            number_format((float) $row['settlement_amount'], 2, '.', ''),
                            $releasedAt,
                            mb_substr((string) $statement['id'], 0, 64),
                        );
                    }
                }

                $token = filled($tx['next_page_token'] ?? null) ? (string) $tx['next_page_token'] : null;

                if ($token === null) {
                    break;
                }
            }
        }

        $next = (string) ($page['next_page_token'] ?? '');

        return new PayoutPage($lines, $next !== '' && ($page['statements'] ?? []) !== [] ? $next : null);
    }

    // ---------------------------------------------------------------- keuangan

    public function fetchOrderFinance(ChannelAccount $account, string $externalOrderId): ?OrderFinanceData
    {
        return TiktokShopFinance::map($this->get($account, '/finance/orders/'.rawurlencode($externalOrderId).'/statement_transactions'));
    }

    // -------------------------------------------------------- panggilan toko

    /**
     * @param  array<string, scalar|null>  $query
     * @return array<string, mixed>
     */
    public function get(ChannelAccount $account, string $path, array $query = []): array
    {
        return $this->withToken($account, fn (string $token) => $this->client->request(
            'GET', $path, $token, $this->cipher($account), $query, null, $account->external_shop_id,
        ));
    }

    /**
     * Banyak GET sekaligus (paralel). Galat per kunci dikembalikan, kecuali
     * token ditolak: token diperbarui lalu semuanya diulang sekali.
     *
     * @param  array<string, array{path: string, query?: array<string, scalar|null>}>  $calls
     * @return array<string, array<string, mixed>|\Throwable>
     */
    public function getMany(ChannelAccount $account, array $calls, int $concurrency): array
    {
        return $this->withToken($account, function (string $token) use ($account, $calls, $concurrency) {
            $results = $this->client->requestMany($calls, $token, $this->cipher($account), $account->external_shop_id, $concurrency);

            foreach ($results as $result) {
                if ($result instanceof TiktokShopTokenRejected) {
                    throw $result;
                }
            }

            return $results;
        });
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, scalar|null>  $query
     * @return array<string, mixed>
     */
    public function post(ChannelAccount $account, string $path, array $body = [], array $query = []): array
    {
        return $this->withToken($account, fn (string $token) => $this->client->request(
            'POST', $path, $token, $this->cipher($account), $query, $body, $account->external_shop_id,
        ));
    }

    /**
     * Unggah berkas ke Open API (token toko, tanpa cipher).
     *
     * @param  array<string, string>  $fields
     * @return array<string, mixed>
     */
    public function upload(ChannelAccount $account, string $path, string $field, string $contents, string $filename, array $fields = []): array
    {
        return $this->withToken($account, fn (string $token) => $this->client->upload(
            $path, $token, (string) $account->external_shop_id, $field, $contents, $filename, $fields,
        ));
    }

    /** Simpan nilai non-rahasia di settings toko tanpa menimpa kunci lain. */
    public function remember(ChannelAccount $account, array $values): void
    {
        $account->forceFill(['settings' => array_merge($account->settings ?? [], $values)])->save();
    }

    private function cipher(ChannelAccount $account): string
    {
        $cipher = $account->setting('shop_cipher');

        if (blank($cipher)) {
            throw new ChannelAuthExpired('Cipher toko TikTok Shop belum ada. Hubungkan ulang toko.');
        }

        return (string) $cipher;
    }

    /**
     * Token segar sebelum memanggil; bila TikTok tetap menolak token,
     * perbarui sekali (dengan kunci per kelompok token) lalu ulangi satu kali.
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

        $token = $account->credential('access_token') ?? throw new ChannelAuthExpired('Toko TikTok Shop belum punya access token. Hubungkan ulang toko.');

        try {
            return $call($token);
        } catch (TiktokShopTokenRejected) {
            $this->refresher->refreshAfterRejection($account, $token);

            try {
                return $call((string) $account->credential('access_token'));
            } catch (TiktokShopTokenRejected $e) {
                throw new ChannelAuthExpired($e->getMessage());
            }
        }
    }

    // ------------------------------------------------------------- pembantu

    private function encodeCursor(int $from, int $until, string $token): string
    {
        return rtrim(strtr(base64_encode((string) json_encode(['from' => $from, 'until' => $until, 'c' => $token])), '+/', '-_'), '=');
    }

    /** @return array{from: int, until: int, c: string} */
    private function decodeCursor(string $cursor): array
    {
        $data = json_decode((string) base64_decode(strtr($cursor, '-_', '+/')), true);

        if (! is_array($data) || ! isset($data['from'], $data['until'])) {
            throw new ChannelPermanentError('Kursor pesanan TikTok Shop tidak sah.');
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
}
