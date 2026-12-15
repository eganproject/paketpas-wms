# Driver Shopee (tahap 3)

Integrasi Shopee Open Platform API v2 di atas lapisan channel bersama
(`docs/CHANNELS.md`), dipindah dari Optima (`wmsxshopee`). Satu app partner
Shopee milik Paketpas melayani semua klien; setiap toko terhubung ke satu
tenant.

| Berkas | Isi |
| --- | --- |
| `app/Channels/Shopee/ShopeeClient.php` | Tanda tangan HMAC, host live/sandbox, klasifikasi galat, rem panggilan per toko |
| `app/Channels/Shopee/ShopeeDriver.php` | Kontrak `ChannelDriver`: pesanan, produk, stok, token, webhook |
| `app/Channels/Shopee/ShopeeOrderMapper.php` | Detail pesanan → `ChannelOrderData`, peta status |
| `app/Channels/Shopee/ShopeeConnector.php` + `Admin/Channels/ShopeeConnectController.php` | Hubungkan toko (OAuth) |
| `app/Channels/Shopee/ShopeeLogistics.php` | Atur kirim, label resi berkelompok |
| `app/Channels/Shopee/ShopeeReturns.php` | Daftar & detail retur |
| `config/shopee.php` | Semua angka & kunci (dari `.env`) |

## Yang perlu disiapkan di server

1. `.env` (jangan di-commit):

   ```
   SHOPEE_ENVIRONMENT=live          # atau sandbox
   SHOPEE_PARTNER_ID=...
   SHOPEE_PARTNER_KEY=...
   SHOPEE_PUSH_KEY=...              # "Live Push Partner Key" di menu Push Mechanism
   CHANNEL_SYNC_ENABLED=false       # true bila siap sinkron terjadwal
   ```

   `SHOPEE_REDIRECT_URL` dan `SHOPEE_WEBHOOK_URL` boleh kosong (dibentuk dari
   `APP_URL`). Isi bila alamat publik berbeda dari `APP_URL`, karena Shopee
   menandatangani push dengan URL persis yang didaftarkan.

2. Console Shopee (app partner):
   - Redirect URL: `https://<domain>/admin/channels/shopee/callback`
   - Push URL: `https://<domain>/api/webhooks/channels/shopee`, nyalakan
     push status pesanan (3), nomor resi (4), dan otorisasi dicabut (2).

3. `php artisan db:seed --class=RolePermissionSeeder` untuk izin baru
   `channels.connect` (Super Admin tiap klien sudah boleh tanpa ini).

4. Cache harus mendukung lock (`CACHE_STORE=database`/`redis`/`file`) dan
   queue worker berjalan.

5. Hubungkan toko: buka `/admin/channels/shopee/connect` sebagai admin klien.
   Toko yang sudah milik klien lain ditolak.

6. Setelah toko terhubung dan listing dipetakan ke barang, nyalakan
   `CHANNEL_SYNC_ENABLED=true`. Kirim stok per toko tetap mati sampai
   `stock_push_enabled` dinyalakan untuk toko itu.

**Jangan jalankan Optima dan Paketpas pada toko yang sama bersamaan.**
Dua sistem yang sama-sama memperbarui token membuat refresh token sekali
pakai hangus, dan dua sistem yang sama-sama polling menggandakan panggilan.

## Cara driver menjaga panggilan tetap sedikit

| | Optima | Paketpas |
| --- | --- | --- |
| Pesanan | poll tiap 5 menit, mundur 10 menit (tiap perubahan terbaca ± 3×) + webhook juga sync | webhook dulu; poll tiap 30 menit bila webhook hidup, 10 menit bila tidak |
| Resi | `get_tracking_number` per pesanan, sampai 100 pesanan tiap 5 menit, tanpa batas umur | hanya saat push resi/status datang, 1 panggilan |
| Stok | SKU berubah tiap menit + **semua SKU tiap 30 menit** + semua SKU setelah sync produk tiap jam | hanya listing yang angkanya berubah; semua paling sering sekali sehari |
| Stok yang ditolak | dikirim ulang tiap menit tanpa jeda | dicatat, dicoba saat angkanya berubah / rekonsiliasi harian |
| Label | prefetch 4–11 panggilan per pesanan, 8 paralel, diulang 30 menit selama 3 hari | dibuat saat diminta, 50 pesanan per panggilan, cek status terbatas |
| Batas laju | ulang 2 dtk/4 dtk, 8 panggilan paralel | toko diistirahatkan dengan jeda berlipat (1 menit s/d 1 jam) |
| Rem total | tidak ada | `SHOPEE_CALLS_PER_MINUTE` (30) per toko; lewat = ditunda |

## Dugaan penyebab peringatan "abnormal API behavior" (14 Des 2026)

Belum dipastikan; ini hasil membaca kode Optima, bukan log Shopee.

1. Kirim stok penuh 3× per jam (`marketplace:push-stock --all` tiap 30
   menit di `routes/console.php:50`, plus setelah sync produk tiap jam di
   `MarketplaceProductSync.php:132`): ratusan sampai ribuan `update_stock`
   per jam dengan angka yang sama.
2. SKU yang ditolak dikirim ulang tiap menit tanpa jeda
   (`StockPushFilter.php:15-24`, `ShopeeStockSync.php:111-114`).
3. `fetchMissingTracking`: satu `get_tracking_number` per pesanan, sampai 100
   pesanan tiap 5 menit (`ShopeeOrderSync.php:617-627`).
4. Prefetch label 4–11 panggilan per pesanan, 8 paralel, job diulang 6× dan
   diantrekan ulang tiap 30 menit selama 3 hari (`ShopeeLogistics.php`,
   `PrepareShippingLabels.php`, `ShippingLabelCache.php`).
5. Ulangi otomatis 2/4 detik saat kena batas laju, termasuk POST, dengan 8
   panggilan paralel (`ShopeeClient.php:318-338`).
6. **Token dikirim ke layanan lain.** `config/services.php:41` dan
   `.env.example:46` mengisi `TOKEN_WEBHOOK_URL` bawaan ke
   `hub.cok-analytics.com`, dan `TokenWebhook.php` mengirim access token dan
   refresh token toko ke sana setiap kali terhubung dan diperbarui. Bila
   layanan itu ikut memakai atau memperbarui token, Shopee melihat token yang
   sama dari IP lain dan refresh token sekali pakai bisa hangus. Perlu dicek
   apakah ini memang disengaja; berbagi token dengan pihak ketiga juga bisa
   melanggar ketentuan Shopee.

Perkiraan kasar: 900–2.500+ panggilan per jam per toko.

## Data pribadi

- `get_order_detail` tidak meminta `recipient_address`; yang disimpan hanya
  nama pengguna Shopee pembeli.
- Payload push yang disimpan hanya kode, nomor pesanan, status, resi, waktu.
- Galat Shopee disensor (`SecretRedactor`) sebelum disimpan; galat koneksi
  tidak membawa URL (yang memuat access token).

## Belum dikerjakan

- Halaman untuk melihat toko, memetakan listing, dan menyalakan kirim stok
  (sekarang lewat tinker/basis data).
- `ShopeeLogistics` dan `ShopeeReturns` belum dihubungkan ke dokumen keluar
  dan retur gudang; keduanya sudah teruji dan siap dipakai.
- Push kode 12 (otorisasi hampir habis) hanya dicatat.
- TikTok Shop (langkah terpisah).
