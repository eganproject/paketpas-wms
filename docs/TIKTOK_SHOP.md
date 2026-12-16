# Driver TikTok Shop (tahap 3b)

Driver `App\Channels\TiktokShop\TiktokShopDriver` memakai lapisan channel
bersama (`docs/CHANNELS.md`) dengan pola yang sama seperti Shopee
(`docs/SHOPEE.md`). Kode diporting dari Optima (repo `wmsxshopee`,
`app/Services/Tiktok/*`), dengan pola panggilan yang lebih hemat.

Semua tes memakai HTTP palsu (`Http::fake`, permintaan lain ditolak). Tidak
ada panggilan ke TikTok asli dan tidak ada kunci asli di repositori.

## Yang perlu disiapkan di server

1. Kunci app partner: masuk sebagai admin platform, buka **Admin Platform ›
   Kunci Marketplace**, isi App Key, App Secret, dan Service ID. Tersimpan
   terenkripsi (`APP_KEY`), App Secret tidak pernah ditampilkan ulang, tiap
   perubahan tercatat. App Secret dipakai juga untuk memeriksa tanda tangan
   webhook. Halaman itu menampilkan redirect URL dan webhook URL untuk
   Partner Center.

   Cadangan bila kolom di halaman kosong: `.env` (jangan di-commit):

   ```
   TIKTOK_SHOP_APP_KEY=...
   TIKTOK_SHOP_APP_SECRET=...
   TIKTOK_SHOP_SERVICE_ID=...       # Partner Center > App & Service, untuk tautan otorisasi
   CHANNEL_SYNC_ENABLED=false       # true bila siap sinkron terjadwal
   ```

   Opsional: `TIKTOK_SHOP_CALLS_PER_MINUTE` (bawaan 60 per toko),
   `TIKTOK_SHOP_LABEL_HOSTS` (daftar host CDN label yang boleh diunduh).

2. Partner Center TikTok Shop (app partner):
   - Redirect URL: `https://<domain>/admin/channels/tiktok-shop/callback`
   - Webhook URL: `https://<domain>/api/webhooks/channels/tiktok_shop`,
     nyalakan status pesanan (1), paket (4), pembatalan (11), retur (2, 12),
     dan otorisasi dicabut (6).
   - Izin (scope) yang dipakai: pesanan, produk (baca + ubah stok),
     logistik/fulfillment, retur & refund, otorisasi toko.

3. `php artisan db:seed --class=RolePermissionSeeder` (izin `channels.*`,
   sama dengan Shopee; cukup sekali).

4. Hubungkan toko: menu Toko Marketplace → **Hubungkan toko TikTok Shop**.
   Satu otorisasi TikTok bisa mencakup beberapa toko; semuanya masuk ke klien
   yang sedang login. Toko yang sudah milik klien lain ditolak. Selama App
   Key/Secret belum ada, halaman itu menjelaskan apa yang kurang; galat
   otorisasi kembali ke Toko Marketplace dengan pesan yang tetap tampil.

5. Setelah listing dipetakan, nyalakan `CHANNEL_SYNC_ENABLED=true`. Kirim
   stok per toko tetap mati sampai saklarnya dinyalakan di halaman toko.

**Jangan jalankan Optima dan Paketpas pada toko TikTok yang sama
bersamaan.** Keduanya akan memperbarui token yang sama (refresh token lama
hangus) dan menggandakan panggilan.

## Cara kerja

- **Token:** access token ± 7 hari, refresh token lebih lama. Diperbarui 5
  menit sebelum habis, atau sekali bila TikTok menolak (105001/105002).
  Toko dengan `open_id` sama (satu otorisasi) berbagi token: perpanjangan
  dikunci per kelompok dan hasilnya disimpan ke semua toko dalam kelompok,
  hanya di tenant yang sama (`SharesCredentials`).
- **Tanda tangan:** HMAC-SHA256 app secret atas path + parameter terurut +
  isi, sesuai TikTok. Token hanya di header `x-tts-access-token`, tidak
  pernah di URL. Pesan galat koneksi dibuang supaya URL berisi app secret
  tidak masuk riwayat.
- **Pesanan:** `/order/orders/search` per jendela 24 jam berdasarkan
  `update_time`, 50 per halaman dengan `page_token`. Isi pesanan sudah
  lengkap, jadi tidak ada panggilan detail per pesanan. Pesanan yang dikirim
  gudang TikTok (FBT) dilewati. Data penerima tidak disimpan.
- **Stok:** satu panggilan `inventory/update` per produk untuk semua SKU-nya
  yang berubah, ke gudang penjualan toko (dicari sekali lalu disimpan).
  Penolakan per SKU dicatat per listing. Hanya stok yang berubah yang
  dikirim, kecuali rekonsiliasi penuh terjadwal.
- **Katalog:** `/product/products/search` 50 produk per halaman, sudah
  beserta SKU; produk DELETED dilewati.
- **Webhook:** tanda tangan `Authorization` = HMAC-SHA256(app secret,
  app key + isi). Pesanan → ambil satu pesanan itu saja. Retur → ambil satu
  retur itu saja lalu siapkan dokumen retur gudang. Jenis lain disimpan dan
  diabaikan tanpa panggilan API.
- **Batas laju:** rem per toko (`TIKTOK_SHOP_CALLS_PER_MINUTE`), jatah per
  pekerjaan (`tiktok_shop.job_budget`), jeda bertahap saat TikTok membalas
  batas laju (36009002/36009004/HTTP 429). Tidak ada ulang otomatis dan
  tidak ada panggilan paralel (Optima mengulang 3x dan 4 paralel).
- **Pengiriman** (`TiktokShopLogistics`): pilihan serah terima dan jadwal
  pickup, atur kirim pickup/drop off, resi per paket, label PDF. Label hanya
  diunduh dari host CDN TikTok lewat https, tanpa header, tanpa mengikuti
  pengalihan, dan harus berupa PDF.
- **Retur** (`TiktokShopReturns`): `/return_refund/returns/search` per
  jendela 15 hari berdasarkan `update_time`. Retur yang barangnya dikirim
  balik menjadi dokumen **Penerimaan Retur** draf seperti Shopee; refund saja
  atau retur batal/ditolak tidak membuat dokumen. Stok baru berubah setelah
  gudang memeriksa dan menyetujui.

## Temuan di Optima (15 Des 2026)

Optima mengirim token TikTok ke pihak ketiga: `TokenWebhook::tiktok()`
dipanggil setiap toko terhubung dan setiap token diperbarui (termasuk toko
lain dalam otorisasi yang sama), mengirim app key, access token, refresh
token, dan id toko ke `services.token_webhook.url`, bawaannya
`https://hub.cok-analytics.com/hook/optisynch`. App secret tidak ikut.
Paketpas tidak punya kode seperti itu: panggilan keluar hanya ke host
TikTok (API, auth, CDN label).

## Belum dikerjakan

- Atur kirim dan label belum dihubungkan ke dokumen keluar gudang (sama
  dengan Shopee): baru tersedia di tingkat kode.
- Harga per channel (tahap 4).
