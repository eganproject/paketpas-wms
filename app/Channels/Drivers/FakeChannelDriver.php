<?php

namespace App\Channels\Drivers;

use App\Channels\Contracts\ChannelDriver;
use App\Channels\Contracts\SupportsListingPublish;
use App\Channels\Contracts\SupportsOrderFinance;
use App\Channels\Contracts\SupportsPayouts;
use App\Channels\Contracts\SupportsPricePush;
use App\Channels\Contracts\SupportsShipping;
use App\Channels\Data\ChannelOrderData;
use App\Channels\Data\CredentialSet;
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
use App\Channels\Exceptions\ChannelPermanentError;
use App\Models\ChannelAccount;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Marketplace tiruan di memori untuk tes. Tidak pernah memanggil jaringan.
 * Juga jadi contoh bentuk driver untuk Shopee/TikTok di tahap 3.
 */
class FakeChannelDriver implements ChannelDriver, SupportsListingPublish, SupportsOrderFinance, SupportsPayouts, SupportsPricePush, SupportsShipping
{
    public const WEBHOOK_SECRET = 'fake-webhook-secret';

    /** @var array<string, list<ChannelOrderData>> per external_shop_id */
    public array $orders = [];

    /** @var array<string, list<ListingData>> */
    public array $listings = [];

    /** @var list<array{account: int, updates: list<StockUpdate>}> */
    public array $stockPushes = [];

    /** @var list<array{account: int, updates: list<PriceUpdate>}> */
    public array $pricePushes = [];

    /** @var array<int, string> listingId => galat harga yang ditolak marketplace */
    public array $rejectPrice = [];

    /** @var list<array{method: string, account: int}> */
    public array $calls = [];

    /** @var array<int, string> listingId => galat yang ditolak marketplace */
    public array $rejectStock = [];

    /** @var array<string, OrderFinanceData> "shopId|orderId" => rincian dana */
    public array $finance = [];

    /** @var list<array{account: int, order: string, method: string}> */
    public array $shipments = [];

    /** @var array<string, string|null> "shopId|orderId" => resi yang terbit saat atur kirim */
    public array $issueTracking = [];

    /** @var array<string, string> "shopId|orderId" => PDF label */
    public array $labels = [];

    /** @var list<array{id: string, parent_id: ?string, name: string, leaf: bool}> */
    public array $categoryTree = [
        ['id' => '100', 'parent_id' => null, 'name' => 'Fashion', 'leaf' => false],
        ['id' => '101', 'parent_id' => '100', 'name' => 'Kaos', 'leaf' => true],
        ['id' => '102', 'parent_id' => '100', 'name' => 'Celana', 'leaf' => true],
    ];

    /** @var array<string, list<array<string, mixed>>> kategori => atribut */
    public array $attributeSpecs = [
        '101' => [
            ['id' => '1', 'name' => 'Merek', 'required' => true, 'type' => 'select', 'custom' => true, 'values' => [['id' => '11', 'name' => 'Tanpa Merek']], 'units' => []],
            ['id' => '2', 'name' => 'Bahan', 'required' => false, 'type' => 'text', 'custom' => true, 'values' => [], 'units' => []],
        ],
    ];

    /** @var array<string, ProductDraft> "shopId|productId" => produk toko */
    public array $products = [];

    /** @var list<array{account: int, request: PublishRequest, id: string}> */
    public array $created = [];

    /** @var list<array{account: int, id: string, request: PublishRequest}> */
    public array $updated = [];

    /** @var list<array{account: int, filename: string, bytes: int}> */
    public array $uploads = [];

    /** @var array<string, list<PayoutLine>> per external_shop_id */
    public array $payouts = [];

    /** @var array<string, string> judul produk => galat yang ditolak saat dibuat */
    public array $rejectCreate = [];

    public int $pageSize = 50;

    public int $batchSize = 50;

    /** @var list<Throwable> galat yang dilempar pada panggilan berikutnya */
    private array $failures = [];

    public function __construct(public RateLimitPolicy $policy = new RateLimitPolicy(['orders' => 60, 'stock' => 60, 'listings' => 60], 60)) {}

    public function channel(): string
    {
        return 'fake';
    }

    public function rateLimits(): RateLimitPolicy
    {
        return $this->policy;
    }

    public function failNextWith(Throwable $e): static
    {
        $this->failures[] = $e;

        return $this;
    }

    public function addOrder(string $shopId, ChannelOrderData $order): static
    {
        $this->orders[$shopId] = array_values(array_filter(
            $this->orders[$shopId] ?? [],
            fn (ChannelOrderData $o) => $o->externalOrderId !== $order->externalOrderId,
        ));
        $this->orders[$shopId][] = $order;

        return $this;
    }

    public function addListing(string $shopId, ListingData $listing): static
    {
        $this->listings[$shopId][] = $listing;

        return $this;
    }

    public function fetchOrders(ChannelAccount $account, CarbonInterface $since, ?string $cursor = null): OrderPage
    {
        $this->call('fetchOrders', $account);

        $all = array_values(array_filter(
            $this->orders[$account->external_shop_id] ?? [],
            fn (ChannelOrderData $o) => $o->updatedAt === null || $o->updatedAt->gte($since),
        ));
        $offset = (int) $cursor;
        $page = array_slice($all, $offset, $this->pageSize);
        $next = $offset + $this->pageSize < count($all) ? (string) ($offset + $this->pageSize) : null;

        return new OrderPage($page, $next, $next === null ? now() : null);
    }

    public function fetchOrder(ChannelAccount $account, string $externalOrderId): ?ChannelOrderData
    {
        $this->call('fetchOrder', $account);

        foreach ($this->orders[$account->external_shop_id] ?? [] as $order) {
            if ($order->externalOrderId === $externalOrderId) {
                return $order;
            }
        }

        return null;
    }

    public function fetchOrderFinance(ChannelAccount $account, string $externalOrderId): ?OrderFinanceData
    {
        $this->call('fetchOrderFinance', $account);

        return $this->finance[$account->external_shop_id.'|'.$externalOrderId] ?? null;
    }

    public function fetchListings(ChannelAccount $account, ?string $cursor = null): ListingPage
    {
        $this->call('fetchListings', $account);

        $all = $this->listings[$account->external_shop_id] ?? [];
        $offset = (int) $cursor;
        $next = $offset + $this->pageSize < count($all) ? (string) ($offset + $this->pageSize) : null;

        return new ListingPage(array_slice($all, $offset, $this->pageSize), $next);
    }

    public function maxStockBatch(): int
    {
        return $this->batchSize;
    }

    public function pushStock(ChannelAccount $account, array $updates): array
    {
        $this->call('pushStock', $account);
        $this->stockPushes[] = ['account' => $account->id, 'updates' => $updates];

        $results = [];
        foreach ($updates as $update) {
            $results[$update->listingId] = isset($this->rejectStock[$update->listingId])
                ? StockPushResult::failed($this->rejectStock[$update->listingId])
                : StockPushResult::ok();
        }

        return $results;
    }

    public function maxPriceBatch(): int
    {
        return $this->batchSize;
    }

    public function pushPrices(ChannelAccount $account, array $updates): array
    {
        $this->call('pushPrices', $account);
        $this->pricePushes[] = ['account' => $account->id, 'updates' => $updates];

        $results = [];
        foreach ($updates as $update) {
            $results[$update->listingId] = isset($this->rejectPrice[$update->listingId])
                ? StockPushResult::failed($this->rejectPrice[$update->listingId])
                : StockPushResult::ok();
        }

        return $results;
    }

    public function refreshCredentials(ChannelAccount $account): CredentialSet
    {
        $this->call('refreshCredentials', $account);

        return new CredentialSet(
            ['access_token' => 'fake-access-'.bin2hex(random_bytes(8)), 'refresh_token' => 'fake-refresh-'.bin2hex(random_bytes(8))],
            now()->addHours(4),
            now()->addDays(30),
        );
    }

    public static function sign(string $body): string
    {
        return hash_hmac('sha256', $body, self::WEBHOOK_SECRET);
    }

    public function verifyWebhook(string $body, array $headers): bool
    {
        $signature = $headers['x-fake-signature'][0] ?? $headers['x-fake-signature'] ?? '';

        return is_string($signature) && hash_equals(self::sign($body), $signature);
    }

    public function parseWebhook(string $body, array $headers): WebhookMessage
    {
        $data = json_decode($body, true);

        if (! is_array($data) || ! isset($data['shop_id'], $data['type'])) {
            throw new ChannelPermanentError('Isi webhook tidak dikenal.');
        }

        return new WebhookMessage(
            externalShopId: (string) $data['shop_id'],
            eventType: (string) $data['type'],
            payload: ['type' => $data['type'], 'order_id' => $data['order_id'] ?? null, 'status' => $data['status'] ?? null],
            externalOrderId: isset($data['order_id']) ? (string) $data['order_id'] : null,
            environment: (string) ($data['environment'] ?? 'live'),
        );
    }

    public function arrangeShipment(ChannelAccount $account, string $externalOrderId, string $method): ?string
    {
        $this->call('arrangeShipment', $account);
        $this->shipments[] = ['account' => $account->id, 'order' => $externalOrderId, 'method' => $method];
        $key = $account->external_shop_id.'|'.$externalOrderId;

        return array_key_exists($key, $this->issueTracking) ? $this->issueTracking[$key] : 'FAKE-'.$externalOrderId;
    }

    public function shippingLabel(ChannelAccount $account, string $externalOrderId): ?string
    {
        $this->call('shippingLabel', $account);

        return $this->labels[$account->external_shop_id.'|'.$externalOrderId] ?? null;
    }

    // ------------------------------------------------ salin & terbitkan produk

    public function categories(ChannelAccount $account): array
    {
        $this->call('categories', $account);

        return $this->categoryTree;
    }

    public function categoryAttributes(ChannelAccount $account, string $categoryId): array
    {
        $this->call('categoryAttributes', $account);

        return $this->attributeSpecs[$categoryId] ?? [];
    }

    public function productDetail(ChannelAccount $account, string $externalProductId): ProductDraft
    {
        $this->call('productDetail', $account);

        return $this->products[$account->external_shop_id.'|'.$externalProductId]
            ?? throw new ChannelPermanentError("Produk {$externalProductId} tidak ditemukan.");
    }

    public function uploadImage(ChannelAccount $account, string $contents, string $filename): string
    {
        $this->call('uploadImage', $account);
        $this->uploads[] = ['account' => $account->id, 'filename' => $filename, 'bytes' => strlen($contents)];

        return 'img-'.count($this->uploads);
    }

    public function createProduct(ChannelAccount $account, PublishRequest $request): PublishResult
    {
        $this->call('createProduct', $account);

        if (isset($this->rejectCreate[$request->title])) {
            throw new ChannelPermanentError($this->rejectCreate[$request->title]);
        }

        $id = 'P'.(9000 + count($this->created));
        $this->created[] = ['account' => $account->id, 'request' => $request, 'id' => $id];
        $variants = [];

        foreach ($request->skus as $index => $sku) {
            $variants[$index] = $request->tiers === [] ? '' : $id.'-V'.$index;
        }

        return new PublishResult($id, $variants, $request->listed ? 'NORMAL' : 'UNLIST');
    }

    public function updateProduct(ChannelAccount $account, string $externalProductId, PublishRequest $request): void
    {
        $this->call('updateProduct', $account);
        $this->updated[] = ['account' => $account->id, 'id' => $externalProductId, 'request' => $request];
    }

    public function listingLimits(): array
    {
        return ['title_max' => 120, 'description_max' => 3000, 'images_max' => 9, 'tiers_max' => 2, 'description_html' => false];
    }

    public function payoutWindowDays(): int
    {
        return 14;
    }

    public function fetchPayouts(ChannelAccount $account, CarbonInterface $from, CarbonInterface $to, ?string $cursor = null): PayoutPage
    {
        $this->call('fetchPayouts', $account);

        $lines = array_values(array_filter(
            $this->payouts[$account->external_shop_id] ?? [],
            fn (PayoutLine $line) => $line->releasedAt === null || ($line->releasedAt->gte($from) && $line->releasedAt->lt($to)),
        ));

        return new PayoutPage($lines);
    }

    /** @return int jumlah panggilan untuk metode tertentu */
    public function callCount(string $method): int
    {
        return count(array_filter($this->calls, fn ($c) => $c['method'] === $method));
    }

    private function call(string $method, ChannelAccount $account): void
    {
        $this->calls[] = ['method' => $method, 'account' => $account->id];

        if ($this->failures !== []) {
            throw array_shift($this->failures);
        }
    }
}
