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
| `app/Channels/ChannelReturnLinker.php`, `app/Jobs/Channels/PullChannelReturns.php` | Retur toko → dokumen retur gudang |
| `config/shopee.php` | Semua angka, plus kunci cadangan dari `.env` |
| `app/Platform/MarketplaceCredentials.php` + `Admin/Platform/MarketplaceCredentialController.php` | Kunci app partner dari halaman Kunci Marketplace (mengalahkan `.env`) |

## Yang perlu disiapkan di server

1. Kunci app partner: masuk sebagai admin platform, buka **Admin Platform ›
   Kunci Marketplace**, isi Lingkungan, Partner ID, Partner Key, dan Push
   Partner Key. Tersimpan terenkripsi (`APP_KEY`) di tabel
   `platform_settings`, tidak pernah ditampilkan ulang, tiap perubahan
   tercatat (siapa, kapan, tanpa nilai). Dipakai juga untuk memeriksa tanda
   tangan push. Halaman itu juga menampilkan redirect URL dan push URL yang
   harus didaftarkan di console.

   Cadangan bila kolom di halaman kosong: `.env` (jangan di-commit):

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

5. Hubungkan toko: menu Toko Marketplace → **Hubungkan toko Shopee** sebagai
   admin klien. Toko yang sudah milik klien lain ditolak. Selama Partner
   ID/Key belum ada, halaman itu menjelaskan apa yang kurang (admin platform
   diarahkan ke Kunci Marketplace, klien diminta menghubungi admin Paketpas).
   Galat otorisasi selalu kembali ke Toko Marketplace dengan pesan yang
   tetap tampil.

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

## Halaman admin (menu Penjualan Marketplace → Toko Marketplace)

Semua halaman hanya menampilkan dan mengubah data klien yang sedang login.

| Halaman | Izin | Isi |
|---|---|---|
| Toko | `channels.view`, ubah: `channels.update` | Status koneksi, jumlah listing belum dipetakan, sinkron terakhir, galat terakhir, saklar toko aktif / tarik pesanan & retur / kirim stok. |
| Pemetaan SKU | `channels.view`, ubah: `channels.map` | Listing per toko; pasangkan manual dengan mengetik SKU internal, kembali ke otomatis, atau cocokkan ulang semua lewat kode SKU. |
| Retur Toko | `channels.view`, siapkan ulang: `channels.map` + `returns.create` | Retur Shopee dan dokumen retur gudang yang disiapkan untuknya. |
| Riwayat Sinkron | `channels.view` | Setiap jalannya sinkron (galat sudah disensor) dan push yang gagal diproses. |

Menyalakan kirim stok wajib mencentang konfirmasi bahwa aplikasi lain
(mis. Optima) sudah berhenti mengirim stok ke toko itu. Kiriman pertama
sesudahnya selalu rekonsiliasi penuh. Hanya listing yang terpasang yang
dikirim stoknya.

## Retur Shopee → dokumen retur gudang

`PullChannelReturns` (tiap `CHANNEL_RETURNS_PULL_MINUTES`, bawaan 60 menit,
hanya toko yang "tarik pesanan & retur"-nya aktif) membaca retur baru per
jendela 15 hari, lalu `ChannelReturnLinker`:

- retur tanpa barang kembali (refund saja/dibatalkan): dicatat, tanpa dokumen;
- barang belum dikirim balik (belum ada resi retur): menunggu; dicek ulang
  lewat detail retur, maks. 10 per jalan;
- ada barang yang belum dipetakan: menunggu pemetaan SKU; begitu dipetakan
  di halaman Pemetaan SKU, dokumen dibuat (tanpa panggilan ke Shopee);
- selain itu: dokumen **Penerimaan Retur** draf (tipe marketplace, resi =
  resi retur, referensi = nomor pesanan, paket dipecah ke barang isinya);
- bila gudang sudah punya dokumen untuk resi/pesanan itu, dokumen itu yang
  ditautkan; dokumen yang dihapus gudang tidak dibuat ulang.

Alur gudang tidak berubah: scan resi retur di Stasiun Retur Marketplace
(dokumen yang disiapkan langsung terbuka dan resinya terverifikasi),
periksa kondisi, ajukan, setujui. Stok baru berubah saat disetujui.
Data pembeli tidak disimpan.

## Belum dikerjakan

- `ShopeeLogistics` (atur pengiriman, cetak label) belum dihubungkan ke
  dokumen keluar gudang; sudah teruji dan siap dipakai.
- Push kode 12 (otorisasi hampir habis) hanya dicatat.
- TikTok Shop (langkah terpisah).
