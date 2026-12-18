# Otomatisasi opsional

Empat otomatisasi yang dinyalakan/dimatikan klien sendiri di **Pengaturan › Pengaturan Modul**.
Semuanya **bawaan mati**. Kodenya di `app/Automation/`, definisinya di
`app/Modules/Definitions/{AutoRestock,ProductionPlanning,DailyReport,ShipSla}.php`.

| Otomatisasi | Saklar | Butuh modul (pemilik SaaS) | Kapan jalan |
|---|---|---|---|
| Restock otomatis | `auto_restock.enabled` | Pembelian (+ Bahan Baku untuk bahan) | sekali sehari mulai 06.00 WIB, dan langsung saat dinyalakan |
| Perencanaan produksi | `production_planning.enabled` | Produksi | sekali sehari mulai 06.00 WIB, dan langsung saat dinyalakan |
| Laporan harian (email) | `daily_report.enabled` | — | sekali sehari mulai jam `daily_report.hour` |
| Pengingat batas kirim | `ship_sla.enabled` | — | tiap 10 menit |

Setelan berbayar ikut aturan `ModuleAccess`: bila modulnya tertutup, kartunya tidak tampil di
Pengaturan Modul dan otomatisasinya tidak berjalan (ditandai "sudah jalan hari ini" supaya tidak
diantrekan ulang).

## Cara kerja (banyak klien)

- Penjadwal: `automation:run` tiap 10 menit (`routes/console.php`, `onOneServer`, `withoutOverlapping`).
  Satu kueri membaca saklar + tanda jalan semua klien aktif dari `app_settings`; hanya yang menyala
  dan jatuh tempo yang diantrekan sebagai `App\Jobs\RunAutomation` (unik per klien+otomatisasi,
  lewat `TenantAwareJob`). Klien yang tidak menyalakan apa pun tidak menimbulkan pekerjaan.
- Tanda harian: `app_settings` `automation.last_run.<kode>` (Y-m-d). Hasil terakhir: `automation.last_result.<kode>` (JSON).
- Manual: `php artisan automation:run --tenant=5 --only=auto_restock --force --sync`.
- Butuh worker antrean berjalan (`QUEUE_CONNECTION=database`, sama dengan sinkron marketplace) dan
  mailer (`MAIL_*`) untuk email.

## Restock otomatis (`App\Automation\RestockPlanner`)

- Bila modul **Prediksi Restock & Stok Mati** (`stock_forecast`) terbuka, barang jadi diambil dari
  `App\Inventory\Forecast\StockForecaster` (lihat `docs/PREDIKSI-STOK.md`): status Habis/Pesan sekarang,
  jumlah = saran pesan prediksi (sudah dikurangi PO & produksi terbuka), tanggal tiba PO = hari ini + waktu tunggu.
  Penjelasan di bawah berlaku bila modul itu tertutup.
- Barang jadi: barang aktif non-paket yang saldo bebasnya (stok - sudah dijanjikan) ≤ stok minimum.
  Jumlah = saran Laporan Restock (`max(kekurangan minimum, perkiraan penjualan × hari cakupan - saldo bebas)`)
  dikurangi yang masih di PO terbuka (draf/dipesan/sebagian) dan produksi terbuka.
- Bahan baku (bila modul Bahan Baku aktif dan setelan menyala): bahan aktif dengan stok minimum.
  Saldo bebas = stok + sedang dipesan - jatah produksi terbuka yang belum dikeluarkan. Perkiraan dari
  pemakaian produksi selama periode.
- Barang yang punya resep (BOM) diserahkan ke Perencanaan Produksi bila modul Produksi aktif
  (setelan `auto_restock.skip_produced`, bawaan menyala).
- **Pemasok langganan** = pemasok PO terakhir (bukan batal) barang itu; bila belum pernah di-PO,
  pemasok Barang Masuk terakhir. Pemasok nonaktif atau tidak ada = dilewati dan disebut di laporan harian.
  Harga = harga PO terakhir, atau HPP barang/bahan.
- Satu draf PO per pemasok (`purchase_orders.origin = auto_restock`). Draf otomatis yang masih draf
  disambung, bukan dibuat baru. Gudang tujuan = gudang default (bisa diganti di draf).
- Tidak pernah memesan sendiri. Setelah draf diperiksa dan **Pesan ke Pemasok**, halaman PO punya kartu
  **Kirim ke Pemasok**: Kirim lewat WhatsApp (`wa.me/<nomor pemasok>?text=…` berisi daftar barang, total,
  dan tautan PDF), Unduh PDF, Salin tautan PDF.
- Tautan PDF untuk pemasok: `GET /po/{tenant}/{po}` bertanda tangan (`URL::temporarySignedRoute`,
  60 hari), tanpa login. Draf dan PO batal tidak bisa dibuka lewat tautan.

## Perencanaan produksi (`App\Automation\ProductionPlanner`)

- Barang jadi dengan resep yang menipis (aturan sama dengan restock). Jumlah dikurangi produksi
  terbuka dan PO terbuka, dibulatkan ke kelipatan hasil satu resep.
- Satu draf Perintah Produksi (`production_orders.origin = auto_plan`) berisi semua barang; draf
  otomatis yang masih draf disambung. Kebutuhan bahan dihitung dari resep; bahan yang kurang ditulis
  di catatan draf. Restock otomatis memesan kekurangan bahan itu (diantrekan sesudah perencanaan).

## Laporan harian (`App\Automation\DailyReportSender`)

- Isi: omzet & pesanan kemarin (`OwnerReportService::sales`), kiriman kemarin, pesanan terbuka dan
  lewat batas, stok kritis (≤ minimum, 10 teratas), bahan di bawah minimum, stok karantina (menumpuk bila
  ≥ `daily_report.quarantine_threshold`), hasil restock/perencanaan terakhir.
- Penerima: `daily_report.recipients` (email dipisah koma); kosong = semua Super Admin aktif.
  Laporan berisi omzet; yang mengatur penerima adalah pemegang `settings.update`.

## Pengingat batas kirim (`App\Automation\ShipSlaNotifier`)

- Resi terbuka (belum dikirim, belum batal) dengan `ship_by` ≤ sekarang + `ship_sla.warn_hours` jam.
- Dashboard: kartu "N pesanan harus dikirim dalam X jam" (bagi pemegang `imports.view`), dengan gudang
  bila multi gudang.
- Email ke **kepala gudang** = pengguna aktif dengan izin `imports.sla_alerts` ("Menerima email
  pengingat batas kirim pesanan", bawaan Super Admin & Admin; bisa diberikan per peran atau per pengguna)
  + `ship_sla.extra_recipients`. Dikelompokkan per gudang.
- Satu resi diingatkan sekali: `shipment_orders.sla_alerted_for` menyimpan batas kirim yang sudah
  diingatkan; bila batasnya berubah, diingatkan lagi. Paling banyak 300 resi per email.

## Tes

`tests/Feature/Automation/AutomationTest.php`.
