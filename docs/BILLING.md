# Langganan & tagihan (tahap 5)

Paketpas menagih tiap klien (tenant) per paket. Semua angka uang dalam
rupiah bulat (`bigint`, tanpa sen). Tidak ada gateway pembayaran sungguhan:
yang ada hanya transfer bank manual yang dikonfirmasi admin platform, plus
gateway palsu khusus tes.

## Yang diputuskan Ega (belum diisi)

- **Paket mana yang membuka Absensi & Karyawan**, dan harganya. Lihat
  "Modul per paket".
- **Harga & batas paket.** `PlanSeeder` hanya membuat contoh `dasar`,
  `bisnis`, `pro` dengan harga Rp 0 dan **nonaktif**. Isi harga dan batas
  di menu Langganan > Paket (admin platform), lalu aktifkan. Seeder tidak
  menimpa paket yang sudah ada.
- **Pajak (PPN).** Mati secara bawaan (`BILLING_TAX_ENABLED=false`). Bila
  dinyalakan, `BILLING_TAX_RATE` (persen) dan `BILLING_TAX_LABEL` dipakai
  dan disalin ke tiap invoice saat terbit, jadi perubahan tarif tidak
  mengubah invoice lama. Harga paket dianggap belum termasuk pajak.
- **Entitas penerbit invoice.** `BILLING_SELLER_NAME`, `_ADDRESS`,
  `_TAX_ID` (NPWP), `_EMAIL`. Disalin ke invoice saat terbit.
- **Rekening tujuan transfer.** `BILLING_BANK_NAME`, `_ACCOUNT_NUMBER`,
  `_ACCOUNT_NAME`. Selama kosong, halaman klien menulis "Rekening tujuan
  belum diatur".
- **Gateway.** Hanya `manual`. Lihat "Menambah gateway" di bawah.
- Lama uji coba (`BILLING_TRIAL_DAYS`, 14), masa tenggang
  (`BILLING_GRACE_DAYS`, 7), invoice terbit berapa hari sebelum periode
  berakhir (`BILLING_INVOICE_DAYS_BEFORE`, 7), ambang peringatan pemakaian
  (`BILLING_WARN_PERCENT`, 80).

## Tabel

- `plans` (global): kode, nama, harga bulanan/tahunan, `trial_days`
  opsional, batas `max_stores`, `max_users`, `max_orders_per_month`,
  `max_skus` (kosong = tanpa batas), `modules` (modul berbayar yang dibuka,
  lihat "Modul per paket"), `is_active`.
- `subscriptions` (per tenant, satu baris per tenant), `subscription_events`
  (riwayat perubahan status).
- `invoices`, `invoice_items`, `payments` (per tenant).
- `billing_sequences` (global): penomoran invoice `INV-PKP/2027/03/00001`,
  urut per tahun, dikunci `lockForUpdate` agar tidak ada nomor ganda.

Semua tabel per tenant memakai `BelongsToTenant`, jadi klien hanya melihat
invoicenya sendiri. Halaman admin platform membaca lintas tenant dengan
`TenantContext::withoutTenancy` secara eksplisit.

## Status langganan

```
trialing --(uji coba habis, invoice gratis/lunas)--> active
trialing --(uji coba habis, invoice belum lunas)--> past_due
active   --(periode habis, invoice belum lunas)----> past_due
past_due --(lunas)---------------------------------> active
past_due --(masa tenggang habis)-------------------> suspended
suspended --(lunas)--------------------------------> active
active/trialing --(batal akhir periode)------------> cancelled (saat periode habis)
apa saja --(batal sekarang, admin platform)--------> cancelled
cancelled/suspended --(aktifkan lagi + lunas)------> active
```

`SubscriptionManager::advance()` menjalankan langkah-langkah di atas
berdasarkan waktu. Invoice periode berikutnya terbit
`invoice_days_before` hari sebelum periode berakhir, jatuh tempo di akhir
periode. Ganti paket tidak memakai prorata: invoice terbuka tanpa
pembayaran tertunda dibatalkan dan diterbitkan ulang dengan harga baru.

## Hanya-baca, bukan hapus data

Status `suspended` dan `cancelled` membuat tenant **hanya-baca**:

- Middleware `EnsureTenantWritable` (grup `web` dan API HP) menolak POST,
  PUT, PATCH, DELETE dengan pesan yang jelas (JSON 423 untuk API). GET
  tetap jalan, jadi semua data bisa dilihat dan diekspor.
- Yang tetap boleh: login/logout, profil, halaman Langganan (supaya bisa
  bayar), halaman admin platform, dan absen dari HP.
- Sinkron marketplace (`channels:dispatch`, pekerjaan antrean, webhook)
  berhenti untuk tenant itu. Setelah aktif lagi, sinkron melanjutkan dari
  kursor terakhir.
- Tidak ada data yang dihapus. Tes `ReadOnlyAndLimitsTest` memeriksa ini.

`tenants.is_active` dari tahap 1 tetap ada sebagai saklar darurat admin
platform (memblokir total), terpisah dari status langganan.

Tenant tanpa langganan (mis. tenant 1, data lama) tidak dibatasi dan tidak
ditagih sampai admin platform memulai uji coba untuknya.

## Pemakaian & batas paket

`UsageMeter` menghitung: toko marketplace yang tidak terputus, pengguna
aktif, SKU aktif, dan dokumen keluar bulan ini. Di atas
`warn_percent` muncul peringatan di semua halaman. Toko, pengguna, dan SKU
adalah **batas keras** (`PlanLimitGuard` menolak menambah baris baru atau
mengaktifkan lagi). Pesanan hanya **batas lunak** (peringatan saja),
supaya gudang tidak berhenti mengirim di tengah bulan. Ubah lewat
`billing.hard_limits`.

## Modul per paket

Sebagian fitur adalah modul berbayar yang hanya terbuka bila paket
langganan klien menyertakannya. Saat ini satu modul:

| Kode | Nama | Isi |
|---|---|---|
| `attendance` | Absensi & Karyawan | Kehadiran harian, izin/sakit/cuti, rekap, data karyawan, jabatan, jam kerja & hari libur, lokasi & mesin absen, absen dari HP |

Modul dijual lewat paket, bukan sebagai biaya terpisah: klien yang ingin
absensi pindah ke paket yang menyertakannya. Jadi tidak ada baris invoice
tambahan; harga paket itulah harganya.

Penentuan per klien (`App\Billing\ModuleAccess`):

1. Setelan manual admin platform di halaman Klien
   (`tenants.module_overrides`): "Selalu aktif" atau "Selalu mati".
2. Klien tanpa langganan: terbuka (sama seperti tanpa batas paket).
3. Selain itu: terbuka hanya bila `plans.modules` paketnya berisi kode
   modul itu. Diatur lewat centang di halaman Paket Langganan.

Tenant 1 dikunci "Selalu aktif" oleh migrasi supaya absensi yang sudah
berjalan tidak tertutup bila kelak tenant 1 diberi paket.

Bila modul tertutup, gagal-tertutup di semua pintu:

- Hak akses `attendance.*`, `leaves.*`, `attendance-settings.*`,
  `employees.*`, `work-shifts.*` ditolak untuk semua pengguna klien itu,
  termasuk Super Admin, jadi menu, tombol, dan pencarian cepat ikut hilang.
- Rute web modul dibungkus middleware `module:attendance` (403).
- API HP `/api/mobile/absen*` dibungkus `module:attendance,mobile`
  (JSON 403 dengan `module_disabled`), dan `can.absen` di `/api/mobile/me`
  bernilai `false`.
- Mesin fingerprint klien itu diperlakukan seperti mesin tak dikenal (401);
  tap tidak disimpan. Mesin ZKTeco biasanya mengirim ulang tap yang belum
  diterima setelah modul dibuka lagi, selama masih tersimpan di mesin,
  tetapi itu perilaku mesin dan tidak dijamin.
- Form Pengguna tidak menampilkan dan tidak mengubah tautan karyawan.
- Tab Kinerja Tim di Ringkasan Bisnis tidak menghitung kehadiran.

Tidak ada data yang dihapus. Tanpa tenant, tenant tak dikenal, langganan
tanpa paket, atau kode modul tak dikenal = tertutup. Tes:
`tests/Feature/Billing/PlanModulesTest.php`.

Menambah modul baru: tambahkan entri di `ModuleAccess::MODULES` (label,
keterangan, awalan hak akses), bungkus rutenya dengan `module:<kode>`, lalu
centang di paket yang menyertakannya.

## Dashboard pemilik (admin platform)

Menu **Admin Platform**, khusus `users.is_platform_admin`:

- **Ringkasan Pemilik** (`/app/platform/overview`): MRR (langganan aktif +
  menunggak; tahunan dibagi 12), pembayaran diterima 6 bulan, invoice belum
  dibayar, transfer menunggu konfirmasi, jumlah klien per status, dan daftar
  perhatian: kontrak minimal yang selesai dalam `BILLING_CONTRACT_WARN_DAYS`
  hari (45), uji coba yang habis dalam 7 hari, klien menunggak/ditangguhkan,
  dan klien berlangganan tanpa login 14 hari. Tenant tempat admin platform
  sendiri berada tidak dihitung sebagai klien.
- **Klien** (`/app/platform/tenants`): daftar dengan paket, status, kontrak,
  login terakhir; klik **Detail** untuk halaman satu klien
  (`/app/platform/tenants/detail?id=`): profil & kontak (PIC, WA, email,
  jenis usaha, kota, alamat, catatan internal), kontrak, modul, langganan
  & tagihan, pengguna (login terakhir), toko marketplace, pesanan 6 bulan,
  pemakaian vs batas paket, dan riwayat.

### Kontrak sewa minimal

`tenants.contract_started_on` + `contract_months` (kosong = bawaan
`BILLING_MIN_CONTRACT_MONTHS`, 6). Tanggal mulai terisi otomatis saat invoice
langganan **berbayar** pertama lunas, dan bisa diubah di halaman detail.
Menghentikan langganan (akhir periode atau sekarang) yang jatuh sebelum
kontrak minimal selesai ditolak kecuali dicentang "Tetap hentikan sebelum
kontrak selesai" (`confirm_early`), dan tercatat di riwayat.

### Invoice sekali bayar (Implementasi & Kustomisasi)

`invoices.kind`: `subscription` (periode) atau `one_time`. Diterbitkan dari
detail klien (bawaan `BILLING_SETUP_FEE` Rp 7.000.000 dan
`BILLING_SETUP_FEE_DESCRIPTION`), butuh klien yang sudah punya langganan.
Dibayar lewat alur yang sama (transfer + konfirmasi) dan tampil di halaman
Langganan klien bersama tagihan periode, tetapi **tidak pernah** mengubah
status/periode langganan, tidak dibatalkan saat ganti paket atau berhenti,
dan tidak memulai kontrak.

### Riwayat perubahan

`platform_audit_logs` (global, `client_tenant_id`) mencatat siapa dan kapan:
klien dibuat, nama/aktif diubah, setiap perubahan modul (setelan lama ->
baru dan hasil akhirnya terbuka/tertutup), profil/kontrak, token API,
paket dibuat/diubah, uji coba, ganti paket, berhenti, aktifkan lagi,
invoice sekali bayar, konfirmasi/tolak/catat pembayaran, batal invoice.
Riwayat ini tidak ikut dikosongkan `reset:data`.

## Pembayaran

1. Klien membuka Langganan, melihat invoice terbuka dan instruksi
   transfer, lalu mengirim nomor referensi transfer. Satu invoice hanya
   boleh punya satu pembayaran yang sedang diperiksa.
2. Admin platform mengonfirmasi (invoice lunas, langganan aktif) atau
   menolak dengan alasan. Admin platform juga bisa mencatat pembayaran
   langsung atau membatalkan invoice terbuka.

### Menambah gateway

Buat kelas yang mengimplementasikan `App\Billing\Gateways\PaymentGateway`:
`initiate()` membuat `Payment` berstatus `pending` dan mengembalikan URL
bayar, `handleWebhook()` memverifikasi tanda tangan dan memanggil
`Payments::confirm()` atau `reject()`. Daftarkan di `billing.gateways`,
pilih lewat `BILLING_GATEWAY`. Webhook masuk di
`POST /api/webhooks/billing/{gateway}`. `FakeGateway` adalah contohnya dan
menolak berjalan di luar lingkungan tes. Kolom `payments.external_id`
unik per gateway supaya webhook ganda tidak mencatat dua kali.

## Penjadwal

`billing:run` (harian 01:00, `withoutOverlapping`, `onOneServer`) hanya
terdaftar bila `BILLING_SCHEDULER_ENABLED=true` (bawaan mati). Bisa juga
dijalankan manual: `php artisan billing:run [--tenant=ID]`.
