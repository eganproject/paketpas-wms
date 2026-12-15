<?php

namespace App\Channels\Contracts;

use App\Channels\Data\ChannelOrderData;
use App\Channels\Data\CredentialSet;
use App\Channels\Data\ListingPage;
use App\Channels\Data\OrderPage;
use App\Channels\Data\RateLimitPolicy;
use App\Channels\Data\StockPushResult;
use App\Channels\Data\StockUpdate;
use App\Channels\Data\WebhookMessage;
use App\Models\ChannelAccount;
use Carbon\CarbonInterface;

/**
 * Kontrak satu marketplace. Driver hanya menerjemahkan API marketplace ke
 * bentuk data seragam (App\Channels\Data); menyimpan, mencocokkan SKU,
 * menghitung stok, membatasi laju, dan mencatat riwayat dikerjakan lapisan
 * channel bersama, sama untuk semua marketplace.
 *
 * Aturan untuk setiap driver:
 *  - Jangan pernah menulis token/kunci ke log atau ke pesan galat.
 *  - Batas laju dari marketplace (HTTP 429, error_rate_limit, dsb.) wajib
 *    dilempar sebagai ChannelRateLimited, jangan diulang sendiri dalam loop.
 *  - Token kedaluwarsa/dicabut dilempar sebagai ChannelAuthExpired.
 *  - Galat yang tidak akan sembuh bila diulang: ChannelPermanentError.
 *    Selain itu: ChannelException biasa (dianggap sementara, diulang nanti).
 */
interface ChannelDriver
{
    /** Kunci channel, mis. "shopee" atau "tiktok_shop". */
    public function channel(): string;

    /** Batas laju yang dipakai lapisan bersama sebelum memanggil driver. */
    public function rateLimits(): RateLimitPolicy;

    /**
     * Satu halaman pesanan yang berubah sejak $since. Kursor null = halaman
     * pertama. OrderPage::$nextCursor null berarti sudah halaman terakhir.
     */
    public function fetchOrders(ChannelAccount $account, CarbonInterface $since, ?string $cursor = null): OrderPage;

    /** Satu pesanan (dipakai saat webhook masuk). Null bila tidak ada. */
    public function fetchOrder(ChannelAccount $account, string $externalOrderId): ?ChannelOrderData;

    /** Satu halaman produk/varian toko. */
    public function fetchListings(ChannelAccount $account, ?string $cursor = null): ListingPage;

    /** Jumlah listing maksimal per panggilan pushStock(). */
    public function maxStockBatch(): int;

    /**
     * Kirim stok beberapa listing sekaligus. Hasil per listing, dengan kunci
     * yang sama dengan StockUpdate::$listingId.
     *
     * @param  list<StockUpdate>  $updates
     * @return array<int, StockPushResult>
     */
    public function pushStock(ChannelAccount $account, array $updates): array;

    /** Perbarui token akses toko. */
    public function refreshCredentials(ChannelAccount $account): CredentialSet;

    /** Tanda tangan webhook sah (memakai kunci aplikasi tingkat platform). */
    public function verifyWebhook(string $body, array $headers): bool;

    /** Ubah isi webhook yang sudah diverifikasi menjadi pesan seragam. */
    public function parseWebhook(string $body, array $headers): WebhookMessage;
}
