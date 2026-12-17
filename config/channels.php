<?php

use App\Channels\Shopee\ShopeeDriver;
use App\Channels\TiktokShop\TiktokShopDriver;

/*
 * Lapisan channel bersama (marketplace). Lihat docs/CHANNELS.md.
 *
 * Kunci aplikasi marketplace (partner key Shopee, app secret TikTok) adalah
 * milik platform Paketpas, bukan milik klien, jadi tempatnya di .env (tahap 3).
 * Token per toko milik klien disimpan terenkripsi di channel_accounts.
 */
return [
    // channel => kelas driver (App\Channels\Contracts\ChannelDriver).
    // Channel yang tidak terdaftar tidak bisa dihubungkan dan webhooknya
    // dijawab 404.
    'drivers' => [
        'shopee' => ShopeeDriver::class,
        'tiktok_shop' => TiktokShopDriver::class,
    ],

    // Sakelar utama penjadwal sinkron (channels:dispatch tiap menit,
    // model:prune harian). MATI bawaan: tanpa ini tidak ada panggilan
    // terjadwal ke marketplace sama sekali. Nyalakan di .env server
    // (CHANNEL_SYNC_ENABLED=true) setelah kredensial partner diisi dan toko
    // pertama dihubungkan. Webhook tetap diterima walau sakelar mati.
    'sync_enabled' => (bool) env('CHANNEL_SYNC_ENABLED', false),

    'credentials' => [
        // Token toko diperbarui bila habis dalam sekian menit (Shopee ± 4 jam).
        'refresh_before_minutes' => (int) env('CHANNEL_REFRESH_BEFORE_MINUTES', 60),
    ],

    'listings' => [
        // Tarik ulang katalog toko (produk baru, SKU berubah) sekali per sekian jam.
        'pull_hours' => (int) env('CHANNEL_LISTINGS_PULL_HOURS', 24),
    ],

    // Retur marketplace: dibaca untuk menyiapkan dokumen retur gudang.
    'returns' => [
        // Tarik daftar retur sekali per sekian menit (hanya toko yang sinkron pesanannya aktif).
        'pull_minutes' => (int) env('CHANNEL_RETURNS_PULL_MINUTES', 60),
        // Tarikan pertama mundur sejauh ini.
        'initial_days' => 15,
        // Retur yang masih menunggu resi/pemetaan dicek ulang satu per satu,
        // paling banyak sekian per jalan, selama sekian hari sejak diajukan.
        'refresh_per_run' => 10,
        'refresh_days' => 30,
    ],

    // Webhook dulu, polling hanya jaring pengaman. Optima menarik pesanan
    // tiap 5 menit dan mengirim SEMUA stok tiap 30 menit; Shopee lalu
    // menandai "abnormal API behavior" (14 Des 2026). Di sini:
    'polling' => [
        // Toko yang webhooknya hidup (ada push dalam 30 menit terakhir).
        'orders_minutes_with_webhook' => (int) env('CHANNEL_POLL_WITH_WEBHOOK_MINUTES', 30),
        // Toko tanpa webhook yang terlihat hidup.
        'orders_minutes_without_webhook' => (int) env('CHANNEL_POLL_WITHOUT_WEBHOOK_MINUTES', 10),
        'webhook_alive_minutes' => 30,
        // Tarikan pertama mundur sejauh ini; tarikan berikutnya tumpang tindih
        // beberapa menit supaya pesanan di batas waktu tidak terlewat.
        'initial_days' => 3,
        'overlap_minutes' => 5,
        // Batas halaman per jalan; sisanya dilanjutkan jalan berikutnya.
        'max_pages' => 20,
        // Shopee: pesanan yang sudah diatur kirim tetapi resinya belum ada di
        // Paketpas diminta resinya per pesanan (2 panggilan masing-masing),
        // paling banyak sekian per tarikan. Jaring pengaman bila push
        // webhook terlewat.
        'tracking_backfill_per_run' => (int) env('CHANNEL_TRACKING_BACKFILL_PER_RUN', 30),
    ],

    'stock' => [
        // Hanya SKU yang angkanya berubah yang dikirim. Kirim ulang semua
        // SKU (rekonsiliasi) paling sering sekali sehari.
        'full_push_hours' => (int) env('CHANNEL_FULL_STOCK_PUSH_HOURS', 24),
        // Perubahan beruntun dikumpulkan dulu sebelum dikirim.
        'debounce_seconds' => (int) env('CHANNEL_STOCK_DEBOUNCE_SECONDS', 30),
    ],

    // Harga per channel (docs/PRICING.md). Kirim harga juga butuh saklar
    // per toko (price_push_enabled, bawaan mati) selain CHANNEL_SYNC_ENABLED.
    'pricing' => [
        // Cadangan: kirim harga yang berubah tiap sekian menit, walau
        // perubahan dari halaman Harga sudah langsung diantrekan.
        'push_minutes' => (int) env('CHANNEL_PRICE_PUSH_MINUTES', 15),
        // Mata uang menurut region toko; region kosong = default_currency.
        'default_currency' => 'IDR',
        'currency_by_region' => [
            'ID' => 'IDR', 'MY' => 'MYR', 'SG' => 'SGD', 'TH' => 'THB',
            'PH' => 'PHP', 'VN' => 'VND', 'US' => 'USD', 'GB' => 'GBP',
        ],
    ],

    // Laba per pesanan: rincian potongan & dana diterima dibaca sekali per
    // pesanan yang sudah selesai (status completed), sedikit demi sedikit.
    'finance' => [
        'pull_minutes' => (int) env('CHANNEL_FINANCE_PULL_MINUTES', 60),
        'per_run' => (int) env('CHANNEL_FINANCE_PER_RUN', 30),
        // Pesanan selesai yang lebih tua dari ini tidak dibaca lagi.
        'max_age_days' => 60,
    ],

    // Salin & Terbitkan Produk (docs/SALIN-PRODUK.md): produk per jalan
    // antrean dan batas produk per kiriman.
    'listing_studio' => [
        'per_run' => (int) env('LISTING_STUDIO_PER_RUN', 5),
        'max_items' => (int) env('LISTING_STUDIO_MAX_ITEMS', 200),
    ],

    // Rekonsiliasi dana (docs/REKONSILIASI-DANA.md): dana pencairan ditarik
    // tiap N jam, mundur sampai lookback_days ke belakang pada tarikan pertama.
    'payouts' => [
        'pull_hours' => (int) env('CHANNEL_PAYOUT_PULL_HOURS', 6),
        'lookback_days' => 60,
        // Pesanan selesai yang belum cair setelah N hari ditandai "terlambat cair".
        'late_days' => (int) env('CHANNEL_PAYOUT_LATE_DAYS', 14),
        // Selisih kecil (pembulatan) yang dianggap cocok.
        'tolerance' => 1,
    ],

    // Packing langsung dari pesanan toko (docs/FULFILLMENT.md).
    'fulfillment' => [
        // Atur kirim & label resi lewat API marketplace. Endpoint ini belum
        // diuji di sandbox, jadi bawaan mati: atur kirim tetap di Seller
        // Center, resinya ikut tertarik saat sinkron pesanan berikutnya.
        // Juga butuh CHANNEL_SYNC_ENABLED=true.
        'shipping_enabled' => (bool) env('CHANNEL_SHIPPING_ENABLED', false),
        // Cara serah terima bawaan bila toko belum mengatur: dropoff / pickup.
        'default_ship_method' => env('CHANNEL_SHIP_METHOD', 'dropoff'),
        // Label disimpan di disk ini, di bawah tenants/{id}/channel-labels.
        'label_disk' => env('CHANNEL_LABEL_DISK', 'local'),
        // Paling banyak sekian pesanan per klik "Atur kirim" massal.
        'max_batch' => 50,
    ],

    'backoff' => [
        'base_seconds' => 60,
        'max_seconds' => 3600,
    ],

    // Riwayat sinkron, catatan stok, dan webhook dihapus setelah sekian hari.
    'retention_days' => 30,
];
