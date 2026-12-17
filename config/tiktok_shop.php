<?php

/*
 * TikTok Shop Partner API (versi 202309), driver tahap 3. Lihat
 * docs/TIKTOK_SHOP.md.
 *
 * App key, app secret, dan service id milik platform Paketpas (satu app di
 * Partner Center untuk semua klien). Diisi admin platform di Admin Platform ›
 * Kunci Marketplace (terenkripsi); nilai .env di bawah hanya cadangan.
 * Baca lewat App\Platform\MarketplaceCredentials, bukan config() langsung. Token per toko milik klien ada di
 * channel_accounts.credentials (terenkripsi).
 *
 * TikTok tidak punya sandbox terpisah: uji memakai toko uji dari Partner
 * Center dengan host yang sama.
 */
return [
    'app_key' => env('TIKTOK_SHOP_APP_KEY'),
    'app_secret' => env('TIKTOK_SHOP_APP_SECRET'),

    // Partner Center > App & Service > Authorization link. Kosong = tautan
    // otorisasi lama berbasis app_key.
    'service_id' => env('TIKTOK_SHOP_SERVICE_ID'),

    'hosts' => [
        'api' => env('TIKTOK_SHOP_API_HOST', 'https://open-api.tiktokglobalshop.com'),
        'auth' => env('TIKTOK_SHOP_AUTH_HOST', 'https://auth.tiktok-shops.com'),
        'authorize' => env('TIKTOK_SHOP_AUTHORIZE_URL', 'https://services.tiktokshop.com/open/authorize'),
    ],

    'version' => '202309',

    'timeout' => (int) env('TIKTOK_SHOP_TIMEOUT', 20),
    'connect_timeout' => (int) env('TIKTOK_SHOP_CONNECT_TIMEOUT', 10),

    // Rem keras: total panggilan API per toko per menit dari Paketpas, apa
    // pun pekerjaannya. Lewat dari ini pekerjaan ditunda ke menit berikutnya.
    'calls_per_minute' => (int) env('TIKTOK_SHOP_CALLS_PER_MINUTE', 60),

    // Jatah pekerjaan per toko per menit (dipakai ChannelThrottle).
    'job_budget' => [
        'orders' => 4,
        'stock' => 4,
        'listings' => 1,
        'returns' => 1,
        'prices' => 2,
        // Salin & Terbitkan Produk dan tarik dana pencairan.
        'publish' => 2,
        'payouts' => 1,
    ],

    // Label resi PDF: A6 (thermal 100x150) atau A5.
    'label_size' => env('TIKTOK_SHOP_LABEL_SIZE', 'A6'),

    // Label massal: berapa panggilan dokumen / unduhan PDF yang berjalan
    // bersamaan. Jatah panggilan per menit (calls_per_minute) tetap berlaku.
    'label_concurrency' => (int) env('TIKTOK_SHOP_LABEL_CONCURRENCY', 8),

    // Label diunduh dari alamat yang diberikan TikTok (doc_url). Hanya https
    // ke domain ini (atau subdomainnya) yang diunduh, tanpa token apa pun.
    'label_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'TIKTOK_SHOP_LABEL_HOSTS',
        'tiktokcdn.com,tiktokcdn-us.com,tiktokshop.com,tiktokglobalshop.com,tiktok-shops.com,ibyteimg.com,ibytedtos.com,byteoversea.com,tiktokv.com',
    ))))),
];
