<?php

/*
 * Shopee Open Platform (API v2), driver tahap 3. Lihat docs/SHOPEE.md.
 *
 * Partner ID & partner key milik platform Paketpas (satu app partner untuk
 * semua klien). Diisi admin platform di Admin Platform › Kunci Marketplace
 * (terenkripsi di platform_settings); nilai .env di bawah hanya cadangan.
 * Baca lewat App\Platform\MarketplaceCredentials, bukan config() langsung. Token per toko milik klien ada di channel_accounts.credentials
 * (terenkripsi).
 */
return [
    // live | sandbox. Satu server memakai satu lingkungan (sama dengan channel_accounts.environment).
    'environment' => env('SHOPEE_ENVIRONMENT', 'live'),

    'partner_id' => env('SHOPEE_PARTNER_ID'),
    'partner_key' => env('SHOPEE_PARTNER_KEY'),

    // "Live Push Partner Key" dari menu Push Mechanism di console Shopee.
    // App lama menandatangani push dengan partner key, jadi keduanya dicoba.
    'push_key' => env('SHOPEE_PUSH_KEY'),

    'hosts' => [
        'live' => env('SHOPEE_LIVE_HOST', 'https://partner.shopeemobile.com'),
        'sandbox' => env('SHOPEE_SANDBOX_HOST', 'https://openplatform.sandbox.test-stable.shopee.sg'),
    ],

    // Alamat yang didaftarkan di console Shopee. Kosong = dibentuk dari APP_URL.
    // Shopee menandatangani push dengan URL persis yang didaftarkan.
    'redirect_url' => env('SHOPEE_REDIRECT_URL'),
    'webhook_url' => env('SHOPEE_WEBHOOK_URL'),

    'timeout' => (int) env('SHOPEE_TIMEOUT', 20),
    'connect_timeout' => (int) env('SHOPEE_CONNECT_TIMEOUT', 10),

    // Rem keras: total panggilan API per toko per menit dari Paketpas, apa
    // pun pekerjaannya. Lewat dari ini driver berhenti dan pekerjaan diulang
    // nanti, bukan dipaksa. Sengaja rendah (lihat docs/SHOPEE.md).
    'calls_per_minute' => (int) env('SHOPEE_CALLS_PER_MINUTE', 30),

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

    // Access token (± 4 jam) diperbarui oleh channels:dispatch bila sisa
    // umurnya di bawah channels.credentials.refresh_before_minutes.

    // Label resi: THERMAL_AIR_WAYBILL (100x150) atau NORMAL_AIR_WAYBILL.
    'label_type' => env('SHOPEE_LABEL_TYPE', 'THERMAL_AIR_WAYBILL'),

    // Label dibuat Shopee secara asinkron: status dicek sebanyak ini untuk
    // satu batch (bukan per pesanan), dengan jeda ms.
    'document_poll_attempts' => (int) env('SHOPEE_DOCUMENT_POLL_ATTEMPTS', 5),
    'document_poll_ms' => (int) env('SHOPEE_DOCUMENT_POLL_MS', 1500),
];
