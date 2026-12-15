# Langganan & tagihan (tahap 5)

Paketpas menagih tiap klien (tenant) per paket. Semua angka uang dalam
rupiah bulat (`bigint`, tanpa sen). Tidak ada gateway pembayaran sungguhan:
yang ada hanya transfer bank manual yang dikonfirmasi admin platform, plus
gateway palsu khusus tes.

## Yang diputuskan Ega (belum diisi)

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
  `max_skus` (kosong = tanpa batas), `is_active`.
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
