# Menaikkan WMS Otosby ke Hostinger

Urutan di bawah disusun menurut apa yang paling sering menggagalkan
penempatan di shared hosting, bukan menurut urutan pekerjaannya.

## 1. Kenali dulu galatnya

Kode 403 dan 500 punya sebab yang sama sekali berbeda. Bacanya begini:

| Yang terlihat | Artinya | Ke bagian |
|---|---|---|
| **403 Forbidden** | Apache menolak melayani folder karena tidak menemukan `index.php` di sana | 2 |
| **500** / halaman putih | PHP jalan tapi gagal — biasanya `vendor/` atau `.env` belum ada | 3 dan 4 |
| Halaman tampil tanpa gaya, atau galat *Vite manifest not found* | Berkas hasil build belum diunggah | 5 |
| **404** di semua halaman kecuali beranda | `mod_rewrite` mati atau `.htaccess` tidak terbaca | 2 |

Galat sebenarnya selalu tercatat di `storage/logs/laravel.log`. Buka itu
lebih dulu sebelum menebak.

## 2. Document root — penyebab 403

Laravel hanya boleh melayani isi folder `public/`. Sisanya berada di luar
jangkauan internet. Ada dua cara memenuhinya:

**Cara pertama, dan yang benar.** Di hPanel Hostinger:
*Websites → Dashboard → Advanced → Website root*, arahkan ke
`public_html/public` (atau ke mana pun folder `public/` proyek berada).

**Cara kedua, bila document root tidak bisa diubah.** Berkas `.htaccess`
di akar proyek sudah menyiapkannya: seluruh permintaan diteruskan ke
`public/`, dan folder kode seperti `app/`, `vendor/`, serta berkas `.env`
ditolak agar tidak ikut terjangkau. Pastikan berkas itu benar-benar
terunggah — berkas berawalan titik sering tersembunyi di pengelola berkas
dan pada klien FTP.

Pastikan juga `mod_rewrite` aktif. Hostinger menyalakannya secara bawaan.

## 3. Dependensi PHP

`vendor/` tidak ikut ke dalam git. Di server:

```bash
composer install --no-dev --optimize-autoloader
```

**Jangan `composer update` di server.** Keduanya terdengar mirip tetapi
berbeda jauh:

- `composer install` memasang versi yang persis tercatat di
  `composer.lock` — sama dengan yang sudah teruji di komputer Anda.
- `composer update` mengabaikan berkas kunci itu dan mencari versi
  terbaru. Artinya server menjalankan kombinasi pustaka yang belum pernah
  dilalui satu pun tes, dan pembaruan yang membawa perubahan tak sesuai
  bisa mematikan aplikasi tanpa ada yang menyentuh kode.

Perintah itu juga rakus memori dan sering gagal di shared hosting. Bila
tidak ada akses SSH, jalankan `composer install --no-dev` di komputer Anda
lalu unggah folder `vendor/` apa adanya.

PHP yang dipakai harus **8.2 ke atas** — atur di hPanel bagian *PHP
Configuration*. Ekstensi yang dibutuhkan: `pdo_pgsql`, `mbstring`,
`openssl`, `tokenizer`, `xml`, `ctype`, `json`, `fileinfo`, `zip`
(`zip` dipakai import dan export Excel).

## 4. Berkas `.env`

`.env` juga tidak ikut ke dalam git — sengaja, karena berisi sandi. Salin
dari `.env.example` lalu sesuaikan:

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://domain-anda.com

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=paketpas
DB_USERNAME=paketpas
DB_PASSWORD=sandi_database
DB_SSLMODE=prefer

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
```

`SESSION_SECURE_COOKIE=true` membuat cookie login hanya dikirim lewat
HTTPS. Isi `true` begitu situsnya memakai SSL (paketpas.tech sudah).

Aplikasi ini memakai **PostgreSQL** (versi 14 ke atas; diuji di 16).
Paket shared hosting Hostinger umumnya hanya menyediakan MySQL, jadi
PostgreSQL dijalankan di VPS sendiri atau di layanan PostgreSQL terkelola.
Bila database ada di server lain, isi `DB_HOST` dengan alamatnya dan
`DB_SSLMODE=require`.

`APP_DEBUG=false` wajib di server. Bila `true`, setiap galat menampilkan
isi berkas dan nilai konfigurasi kepada siapa pun yang membuka halamannya.

Lalu:

```bash
php artisan key:generate      # mengisi APP_KEY
php artisan migrate --force   # membuat seluruh tabel
php artisan db:seed --class=RolePermissionSeeder
```

Seeder itu membuat izin, tiga role, dan akun `admin@paketpas.test`
dengan sandi `password`. **Ganti sandinya begitu berhasil masuk.**

## 5. Berkas hasil build — *Vite manifest not found*

Pesan itu berarti `public/build/manifest.json` tidak ada di server. Laravel
membaca berkas tersebut untuk mengetahui nama berkas CSS dan JS yang
sebenarnya, karena namanya ber-hash dan berubah setiap kali dibangun.

Hostinger tidak menyediakan Node, jadi `npm run build` tidak bisa
dijalankan di server. Karena itu hasil build **ikut masuk repositori** —
`.gitignore` sudah disesuaikan untuk itu.

Setiap kali ada perubahan tampilan:

```bash
npm run build          # di komputer Anda
git add public/build
git commit -m "build ulang aset"
```

lalu naikkan seperti biasa. Bila mengunggah lewat FTP, kirim seluruh isi
`public/build/` — folder `assets/` beserta `manifest.json` di sampingnya.
Ketiganya harus berpasangan: manifest menyebut nama berkas ber-hash, dan
memperbarui salah satu saja membuat rujukannya meleset.

Isi yang benar hanya tiga berkas, sekitar 300 KB seluruhnya:

```
public/build/manifest.json
public/build/assets/app-<hash>.css
public/build/assets/app-<hash>.js
```

Bila halaman tampil tanpa gaya sama sekali padahal berkasnya sudah ada,
periksa `public/hot`. Berkas itu hanya muncul saat `npm run dev` dan
membuat Laravel mencari server pengembangan yang tidak ada di hosting —
hapus bila ikut terunggah.

## 6. Izin berkas

```bash
chmod -R 755 storage bootstrap/cache
```

Folder `storage/` harus bisa ditulis — di situlah log, cache, dan sesi
disimpan. Bila tidak bisa ditulis, galatnya justru 500, bukan 403.

Terakhir, sambungkan folder unggahan publik:

```bash
php artisan storage:link
```

## 7. Setelah semuanya jalan

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Ketiganya mempercepat setiap permintaan. **Ulangi tiap kali `.env` atau
route berubah** — konfigurasi yang sudah ter-cache tidak lagi membaca
`.env`, sehingga perubahan yang tidak diikuti `config:cache` seolah-olah
tidak berpengaruh.

Bila suatu saat ada yang aneh setelah pembaruan, bersihkan dulu:

```bash
php artisan optimize:clear
```

## 8. Pembaruan yang mengubah basis data

Urutan bakunya setiap kali menarik pembaruan:

```bash
git pull
composer install --no-dev --optimize-autoloader   # bila composer.lock berubah
php artisan migrate --force                       # bila ada migrasi baru
php artisan optimize:clear
```

`migrate` aman diulang: yang sudah pernah dijalankan dilewati.

### Izin baru

Sebagian pembaruan memperkenalkan izin baru — misalnya `reports.view` untuk
Laporan Stok, `imports.cancel` untuk menandai resi batal, atau
`opnames.export` untuk mengunduh hasil stok opname, atau `inbounds.export`
untuk mengunduh laporan barang masuk. Izin itu
tersimpan sebagai baris di basis data, bukan di kode, jadi ia belum ada di
server sampai seedernya dijalankan lagi:

```bash
php artisan db:seed --class=RolePermissionSeeder
```

Perintah itu aman diulang: izin yang sudah ada diperbarui, tidak digandakan.
Tetapi ada dua akibat sampingan yang perlu diketahui lebih dulu:

- **Izin ketiga role bawaan disetel ulang** ke daftar di dalam seeder. Bila
  Anda pernah menyesuaikan izin Admin atau Staff Gudang lewat halaman
  *Hak Akses*, penyesuaian itu kembali seperti semula. Role yang Anda buat
  sendiri tidak tersentuh.
- **Sandi akun `admin@paketpas.test` kembali menjadi `password`.** Bila akun
  itu masih dipakai, ganti sandinya lagi setelah seeder selesai.

### Resi batal yang sudah telanjur masuk

Status pesanan sudah ikut tersimpan sejak import pertama, tetapi dulu tidak
pernah dibaca. Import berikutnya membacanya sendiri; untuk data yang sudah
telanjur masuk ada perintah tersendiri:

```bash
php artisan waybills:flag-cancelled            # lihat dulu, tidak menulis apa pun
php artisan waybills:flag-cancelled --apply    # baru menandai
```

Tanpa `--apply` perintah itu hanya menampilkan seluruh status yang ada beserta
jumlahnya, dan mana yang akan terbaca sebagai batal. Jalankan yang pertama
lebih dulu: menandai resi batal berarti paketnya tidak bisa lagi discan maupun
dikirim, dan keputusan seperti itu diambil setelah melihat.

Pemegang role Super Admin tidak perlu menunggu seeder — role itu melewati
seluruh pemeriksaan izin, jadi halaman barunya langsung terbuka. Yang
membutuhkannya adalah role lain, dan setelah seeder dijalankan izinnya bisa
diatur seperti biasa lewat *Pengaturan → Pengguna & Akses → Hak Akses*.

## 9. Update aplikasi Android otomatis (VPS)

Setiap perubahan aplikasi Android yang masuk `main` dibangun GitHub Actions,
lalu APK-nya dikirim langsung ke server WMS. HP ditawari pembaruan tanpa ada
yang mengunggah APK manual. Sekali atur:

1. Buat token acak, mis. `openssl rand -hex 32`.
2. `.env` server: `MOBILE_APP_PUBLISH_TOKEN=<token itu>`, lalu
   `php artisan config:clear` (atau `config:cache`).
3. GitHub repo → *Settings → Secrets and variables → Actions*:
   - `WMS_PUBLISH_URL` = alamat WMS, mis. `https://wms.domain.com`
     (boleh beberapa server, dipisah spasi)
   - `WMS_PUBLISH_TOKEN` = token yang sama
   - secret kunci tanda tangan `WMS_KEYSTORE_*` (lihat `android/README.md`).
     Tanpa itu APK tidak dikirim, karena APK berkunci debug tidak bisa
     menimpa aplikasi di HP.
4. Batas unggah (APK ± 30 MB):
   - Nginx: `client_max_body_size 100M;` di blok `server`, lalu `nginx -s reload`.
   - PHP-FPM: `public/.user.ini` sudah menaikkan ke 100 MB; bila tidak terbaca,
     atur `upload_max_filesize = 100M` dan `post_max_size = 110M` di php.ini.
5. `php artisan migrate` (tabel `mobile_app_releases`).

Hasilnya terlihat di *Pengaturan → Aplikasi Android*. Versi yang bermasalah
bisa dinonaktifkan di sana; HP lalu ditawari versi aktif sebelumnya.

## 10. Multi-tenant: admin platform dan klien baru

Paketpas melayani beberapa klien (tenant) dalam satu basis data. Semua data
yang ada sebelum pembaruan ini menjadi milik tenant #1.

**Admin platform** adalah pengelola Paketpas sendiri, terpisah dari Super
Admin tiap klien. Hanya admin platform yang bisa membuka *Aplikasi Android*
(rilis APK berlaku untuk HP semua klien) dan *Klien (Tenant)*. Setelah
pembaruan ini tidak ada yang otomatis menjadi admin platform, jadi tetapkan
sekali di server:

```bash
php artisan platform:admin email-anda@contoh.com
php artisan platform:admin email-anda@contoh.com --revoke   # mencabut
```

Kiriman APK otomatis dari GitHub Actions tidak terpengaruh (memakai token,
bukan akun).

**Klien baru** dibuat dari halaman *Pengaturan → Aplikasi & Integrasi →
Klien (Tenant)*, atau dari server:

```bash
php artisan tenant:create "Nama Klien" --admin-email=admin@klien.com
```

Perintah itu membuat tenant, tiga role bawaan, dan admin pertamanya. Bila
`--password` tidak diisi, sandi sementara dibuat acak dan ditampilkan sekali.

- **Menonaktifkan klien** (centang *Aktif* di halaman yang sama) langsung
  menutup login web dan HP penggunanya, menolak token API stoknya, dan
  menolak mesin absennya. Data tidak dihapus.
- **Token API stok per klien** dibuat dengan tombol *Token API baru* dan hanya
  ditampilkan sekali. `STOCK_API_TOKEN` di `.env` tetap berlaku untuk tenant
  `STOCK_API_TOKEN_TENANT_ID` (bawaan: 1).
- **Perintah konsol** yang menyentuh data (mis. `waybills:flag-cancelled`)
  menerima `--tenant=ID`; selama hanya ada satu tenant, tenant itu dipakai
  otomatis.
- **`db:seed --class=RolePermissionSeeder`** hanya menyetel ulang role
  tenant #1. Role klien lain tidak tersentuh.
- **Berkas unggahan baru** disimpan di `tenants/{id}/...`. Berkas lama tetap
  di tempatnya dan tidak perlu dipindah.

## 11. Marketplace (Shopee, TikTok Shop)

Detail lengkap di `docs/SHOPEE.md` dan `docs/TIKTOK_SHOP.md`. Ringkasnya:

1. Jalankan `php artisan migrate` (tabel `platform_settings` untuk kunci
   marketplace), lalu masuk sebagai admin platform dan buka
   **Admin Platform › Kunci Marketplace**. Isi kunci Shopee (lingkungan,
   Partner ID, Partner Key, Push Partner Key) dan TikTok Shop (App Key,
   App Secret, Service ID). Kunci rahasia disimpan terenkripsi dengan
   `APP_KEY` dan tidak pernah tampil ulang; siapa yang mengubah tercatat
   di halaman itu. Hanya admin platform yang bisa membukanya, Super Admin
   klien tidak.
   Cara lama tetap jalan sebagai cadangan: `SHOPEE_ENVIRONMENT`,
   `SHOPEE_PARTNER_ID`, `SHOPEE_PARTNER_KEY`, `SHOPEE_PUSH_KEY`,
   `TIKTOK_SHOP_APP_KEY`, `TIKTOK_SHOP_APP_SECRET`,
   `TIKTOK_SHOP_SERVICE_ID` di `.env` dipakai bila kolom di halaman
   kosong. Nilai di halaman mengalahkan `.env`. Jangan pernah di-commit.
   Selama Partner ID/Key (atau App Key/Secret) belum ada, tombol
   *Hubungkan toko* menjelaskan apa yang kurang dan tetap di halaman Toko
   Marketplace.
2. Halaman yang sama menampilkan alamat yang harus didaftarkan. Shopee:
   redirect URL `https://<domain>/admin/channels/shopee/callback` (di
   console isi domainnya) dan Live Push URL
   `https://<domain>/api/webhooks/channels/shopee`. TikTok Shop (Partner
   Center): redirect URL `https://<domain>/admin/channels/tiktok-shop/callback`
   dan webhook URL `https://<domain>/api/webhooks/channels/tiktok_shop`.
3. `php artisan db:seed --class=RolePermissionSeeder` untuk izin
   `channels.view`, `channels.connect`, `channels.update`, `channels.map`
   (lihat catatan seeder di bagian 8). Role Admin mendapatkannya; Staff
   Gudang tidak.
4. Jalankan queue worker, dan pakai cache yang mendukung lock.
5. Sinkron terjadwal mati sampai `CHANNEL_SYNC_ENABLED=true`, lalu
   `php artisan config:cache`. Pastikan cron `schedule:run` sudah ada.
6. Jangan biarkan Optima dan Paketpas melayani toko yang sama bersamaan
   (Shopee maupun TikTok).
7. Jangan ganti `APP_KEY`: token toko dan kunci marketplace terenkripsi
   dengannya. Bila terpaksa diganti, isi ulang kunci di Kunci Marketplace
   dan hubungkan ulang semua toko.

## 12. Harga per channel

Detail di `docs/PRICING.md`. Ringkasnya:

1. `php artisan migrate`, lalu
   `php artisan db:seed --class=RolePermissionSeeder` untuk izin
   `prices.view`, `prices.update`, `prices.view_cost`. Admin
   mendapatkannya; berikan `prices.view_cost` (melihat HPP) hanya ke role
   yang memang boleh.
2. Isi HPP dan harga dasar. SKU tanpa HPP tidak pernah dikirim.
3. Kirim harga hanya jalan bila `CHANNEL_SYNC_ENABLED=true` dan saklar
   "Kirim harga" toko dinyalakan (bawaan mati). Interval kirim ulang:
   `CHANNEL_PRICE_PUSH_MINUTES` (bawaan 15).
4. Endpoint harga Shopee dan TikTok Shop belum diuji ke API sungguhan:
   cek di sandbox dulu sebelum menyalakan saklar di toko asli.
5. Jangan biarkan Optima atau Seller Center lain mengubah harga toko yang
   sama secara otomatis bersamaan.

## 13. Langganan & tagihan

Detail di `docs/BILLING.md`. Ringkasnya:

1. `php artisan migrate`, lalu
   `php artisan db:seed --class=RolePermissionSeeder` (izin `billing.view`,
   `billing.pay`) dan, bila mau contoh paket,
   `php artisan db:seed --class=PlanSeeder` (harga Rp 0, nonaktif).
2. Isi harga dan batas paket di Langganan > Paket, lalu aktifkan.
3. Isi `.env`: `BILLING_SELLER_NAME/ADDRESS/TAX_ID/EMAIL`,
   `BILLING_BANK_NAME/ACCOUNT_NUMBER/ACCOUNT_NAME`, dan pajak
   (`BILLING_TAX_ENABLED`, `BILLING_TAX_RATE`, `BILLING_TAX_LABEL`) bila
   dipakai. Jalankan `php artisan config:cache` setelahnya.
4. Mulai uji coba per klien di Langganan > Tagihan Klien. Klien tanpa
   langganan (termasuk tenant 1) tidak dibatasi.
5. Penjadwal perpanjangan & invoice mati sampai
   `BILLING_SCHEDULER_ENABLED=true`. Coba dulu dengan
   `php artisan billing:run --tenant=ID` di satu klien.
6. Tenant yang ditangguhkan hanya-baca dan sinkron marketplacenya berhenti;
   datanya tidak dihapus.

## 14. Alokasi stok & laba per pesanan

1. `php artisan migrate` (tabel `channel_stock_allocations`, kolom jatah di
   `channel_accounts`, kolom dana & isian manual di `channel_orders`, HPP per
   baris di `channel_order_items`). Tidak ada izin baru.
2. Tanpa jatah apa pun, stok yang dikirim sama seperti sebelumnya.
3. Rincian dana pesanan ikut `CHANNEL_SYNC_ENABLED` dan saklar sinkron
   pesanan toko. Interval: `CHANNEL_FINANCE_PULL_MINUTES` (bawaan 60),
   `CHANNEL_FINANCE_PER_RUN` (bawaan 30). Endpoint dana Shopee/TikTok belum
   diuji ke API sungguhan: cek di sandbox dulu.
4. Pesanan yang masuk sebelum pembaruan ini belum punya HPP per baris; laba
   pesanan itu tampil kosong.

## 16. Modul per paket (Absensi & Karyawan)

Detail di `docs/BILLING.md`, bagian "Modul per paket". Ringkasnya:

1. `php artisan migrate` (kolom `plans.modules` dan
   `tenants.module_overrides`). Migrasi ini mengunci tenant 1 ke
   "Selalu aktif" untuk Absensi & Karyawan, jadi absensi yang sudah
   berjalan tidak berubah. Tidak ada izin baru, tidak perlu seeder.
2. Di Admin Platform > Paket Langganan, centang **Absensi & Karyawan** pada
   paket yang boleh memakainya. Paket yang sudah ada tidak berisi modul
   apa pun setelah migrasi.
3. Klien yang langganannya memakai paket tanpa modul itu langsung
   kehilangan menu Absensi, halaman absensi/karyawan/jabatan/jam kerja/
   lokasi & mesin absen, absen dari HP, dan mesin fingerprintnya ditolak.
   Datanya tetap ada dan kembali utuh setelah pindah paket.
4. Pengecualian per klien: Admin Platform > Klien, kolom Modul
   ("Ikut paket", "Selalu aktif", "Selalu mati").
5. Klien tanpa langganan sama sekali tetap mendapat semua modul.
6. Rollback (`php artisan migrate:rollback --step=1`) hanya menghapus dua
   kolom itu; semua klien kembali punya akses penuh.

## 17. Tampilan admin baru (Next.js, alamat `/app`)

Tampilan admin baru (gaya "nomor 5") ada di folder `frontend/`. Ia **tidak
butuh Node di server**: hasil build berupa berkas statis yang dilayani
Laravel sendiri. Ini satu-satunya tampilan admin: halaman Blade admin
sudah dihapus. Tampilan ini mengambil data dari controller di alamat
`/admin/...` dalam bentuk JSON; alamat `/admin/...` yang dibuka langsung
di peramban (bookmark lama, kembali dari otorisasi Shopee/TikTok)
dialihkan ke halaman yang sama di `/app`.

**Asumsi server** (spesifikasi VPS belum diketahui, jadi dibuat seringan
mungkin):

- tidak ada proses Node/PM2 yang harus jalan terus, tidak ada port baru;
- RAM tambahan di server: nol; ukuran berkas ± 13 MB;
- PHP 8.2+, Apache (`.htaccess` bawaan) atau Nginx, seperti sekarang;
- `npm run build` butuh Node 20.9+ dan sekitar 2 GB RAM. Karena itu build
  dikerjakan di GitHub Actions atau di laptop, bukan di server kecil.

### Urutan pemasangan

1. Naikkan kode seperti biasa (`git pull`, `composer install --no-dev`,
   `php artisan migrate --force`, `php artisan config:cache`,
   `php artisan route:cache`, `php artisan view:clear`).
   Tampilan admin hanya ada di `/app`, jadi langkah 2 wajib dikerjakan
   langsung setelah langkah 1.
2. Pasang hasil build, pilih salah satu:
   - **Dari GitHub Actions (disarankan).** Buka tab *Actions* → workflow
     *Tampilan admin (Next.js)* → run terbaru di `main` → unduh artefak
     `paketpas-frontend`. Di dalamnya ada `paketpas-frontend.zip`; ekstrak
     di folder proyek (akar Laravel):

     ```bash
     cd /path/ke/proyek
     unzip -o paketpas-frontend.zip   # mengisi storage/frontend dan public/frontend-assets
     ```

     Lewat hPanel/FTP: unggah zip ke akar proyek lalu ekstrak di sana.
   - **Build di laptop.**

     ```bash
     cd frontend
     npm ci
     npm run build      # otomatis menyalin ke ../storage/frontend dan ../public/frontend-assets
     ```

     lalu unggah dua folder itu ke tempat yang sama di server.
   - **Build di VPS** hanya bila Node 20.9+ terpasang dan RAM ≥ 2 GB:
     sama dengan perintah di atas, dijalankan di server.
3. Selesai. Setelah masuk, pengguna dibawa ke `/app`.

Setiap kali isi `frontend/` berubah, ulangi langkah 2 saja.

### Web server

- Folder `public/app` **tidak boleh ada**. Alamat `/app` harus jatuh ke
  `index.php` (Laravel memeriksa login lalu mengirim halaman). Skrip build
  menghapusnya bila tersisa dari percobaan lama.
- `public/frontend-assets/` berisi JS/CSS bernama hash dan dilayani
  langsung oleh web server. Apache tidak perlu diubah. Untuk Nginx,
  konfigurasi Laravel standar sudah cukup; boleh ditambah cache panjang:

  ```nginx
  location /frontend-assets/ {
      expires 1y;
      add_header Cache-Control "public, immutable";
      try_files $uri =404;
  }
  ```

### Bila ada masalah

Tampilan lama (Blade) sudah tidak ada, jadi tidak ada saklar untuk kembali
ke sana. Bila build baru bermasalah, pasang lagi artefak build sebelumnya
(langkah 2) lalu `php artisan config:cache`. Baris `FRONTEND_UI` di `.env`
tidak dipakai lagi dan boleh dihapus.

### Pemeriksaan setelah pasang

- `https://domain/app` saat belum login → diarahkan ke `/login`.
- Setelah login → beranda baru tampil, menu kiri sesuai izin pengguna.
- `https://domain/frontend-assets/_next/...` (lihat sumber halaman) → 200.
- Pengguna tanpa izin HPP tidak melihat kolom HPP/laba .

Panduan untuk pengembang (memindahkan atau mengubah halaman, jembatan
JSON, tes) ada di `frontend/PORTING.md` dan `frontend/README.md`.

## 18. Packing langsung dari pesanan toko

Desain: `docs/FULFILLMENT.md`. Setelah deploy: `php artisan migrate`.

| Variabel | Bawaan | Arti |
|---|---|---|
| `CHANNEL_SHIPPING_ENABLED` | `false` | Tombol Atur kirim & Label. Nyalakan hanya setelah diuji di sandbox Shopee/TikTok. |
| `CHANNEL_SHIP_METHOD` | `dropoff` | `dropoff` atau `pickup`; bisa ditimpa per toko (`ship_method`). |
| `CHANNEL_LABEL_DISK` | `local` | Disk penyimpanan label PDF. |

Pesanan gudang hanya datang dari toko yang terhubung (Import Resi dan
Pre Order sudah dihapus, lihat bagian 19). Urutan aman:
1. Hubungkan toko, petakan SKU, nyalakan `CHANNEL_SYNC_ENABLED`. Cek Pesanan › Dari Toko: pesanan dengan resi muncul di Pesanan.
2. Setelah uji sandbox, nyalakan `CHANNEL_SHIPPING_ENABLED`.

Rollback migrasi ditolak selama ada pesanan gudang yang berasal dari toko.

## 19. Pre Order dan Import Resi dihapus

Pre Order (periode PO, produk PO) dan Import Resi (unggah Excel resi,
riwayat batch) sudah dihapus. Pesanan gudang hanya datang dari toko
Shopee/TikTok Shop yang terhubung; penjualan di luar toko dicatat di
Pesanan › Penjualan Manual.

Batas kirim pesanan biasa kini satu angka untuk semua pesanan: tombol
**Batas kirim: N hari** di halaman Pesanan (bawaan 2 hari, atau angka yang
sudah tersimpan). Pesanan express tetap harus dikirim hari itu.

Setelah deploy: `php artisan migrate --force`. Migrasi
`2026_12_17_000001_drop_pre_order_and_shipment_import` **menghapus permanen**
tabel `product_po_periods`, `shipment_imports`, `shipment_import_failures`
beserta kolom `products.is_preorder`, `products.po_days`, dan
`shipment_orders.shipment_import_id`. Pesanan yang sudah ada tetap ada.
Cadangkan database dulu bila data itu masih ingin disimpan
(`pg_dump -t product_po_periods -t shipment_imports -t shipment_import_failures`).
Rollback membuat ulang tabel dan kolomnya dalam keadaan kosong.

Baris `SHIPMENT_IMPORT_ENABLED` di `.env` tidak dipakai lagi dan boleh dihapus.

## Update sekali jalan (`update-paketpas`)

Di VPS (layout docs/DEPLOY-VPS.md: user `paketpas`, folder `/var/www/paketpas`),
seluruh rangkaian update dijalankan satu perintah, sebagai root:

```bash
update-paketpas
```

Isinya (`deploy/update-paketpas.sh`): backup database ke `/root/backup-paketpas`
(10 terakhir disimpan), `artisan down`, `git pull --ff-only`, `composer install
--no-dev`, `migrate --force`, build tampilan admin Next.js bila folder
`frontend/` berubah, `config:cache` + `route:cache` + `view:clear`, restart
`paketpas-worker:*`, `accounting:catch-up`, `artisan up`. Gagal di tengah
jalan: berhenti dan situs tetap maintenance; jalankan lagi setelah diperbaiki.

Pilihan: `--build-frontend` (paksa build), `--rebuild-journals` (jurnal semua
klien dibangun ulang penuh), `--skip-backup`.

Pasang sekali:

```bash
cd /var/www/paketpas && sudo -u paketpas git pull --ff-only
chmod +x deploy/update-paketpas.sh
ln -sf /var/www/paketpas/deploy/update-paketpas.sh /usr/local/bin/update-paketpas
```

Jangan jalankan `db:seed --class=RolePermissionSeeder` di server: seeder itu
mereset password `admin@paketpas.test` dan role tenant #1. Izin baru
ditambahkan lewat migrasi.

### Membuat akun login dari server

Untuk menambah akun (misalnya akun pribadi pemilik) tanpa seeder:

```bash
cd /var/www/paketpas
sudo -u paketpas php artisan user:create email@anda.com --name="Nama Anda" --platform-admin
```

Bawaannya role `super-admin` di tenant #1 dan sandi acak yang tampil sekali
(ganti lewat menu Profil). Opsi lain: `--role=admin`, `--tenant=2`,
`--password=...`. Menjalankan ulang untuk email yang sama hanya memperbarui
role; tambahkan `--reset-password` untuk sandi baru. Akun lain tidak disentuh.
