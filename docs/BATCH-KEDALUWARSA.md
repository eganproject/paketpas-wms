# Batch & Kedaluwarsa (FIFO / FEFO / LIFO)

Modul opsional `lot_tracking` (Pengaturan Modul: **Batch & Kedaluwarsa**). Mencatat
kode batch (lot) dan tanggal kedaluwarsa tiap barang per gudang, menentukan batch mana
yang keluar lebih dulu, dan (opsional) menilai HPP per batch. Mati = semua layar dan
pencatatan batch diam; stok gudang tetap berjalan seperti biasa.

## Setelan (Pengaturan Modul › Batch & Kedaluwarsa)

| Kunci | Arti | Bawaan |
| --- | --- | --- |
| `lots.method` | Metode stok keluar: `fifo` (masuk duluan keluar duluan), `fefo` (kedaluwarsa duluan keluar duluan), `lifo` (masuk terakhir keluar duluan) | `fifo` |
| `lots.costing` | Metode HPP: `average` (rata-rata bergerak) atau `lot` (ikuti batch yang keluar, FIFO/FEFO) | `average` |
| `lots.require_inbound` | Kode batch wajib di Barang Masuk | mati |
| `lots.require_expiry` | Tanggal kedaluwarsa wajib di Barang Masuk | mati |
| `lots.near_expiry_days` | Batas "segera kedaluwarsa" (hari) | 30 |

**LIFO** tidak diakui PSAK 14 maupun aturan pajak Indonesia untuk menilai persediaan.
Paketpas memakai LIFO hanya untuk urutan ambil barang; bila LIFO dipilih,
`LotLedger::costing()` selalu `average` walaupun `lots.costing = lot`. Layar
pengaturan menampilkan peringatan saat LIFO dipilih.

## Konsep

- **Saldo batch** (`stock_lots`): per gudang, per barang, per kode batch (unik). Punya
  `stock` (layak jual), `damaged_stock` (karantina), `expiry_date`, `received_at`
  (dasar urutan FIFO/LIFO, ikut terbawa saat pindah gudang), dan `unit_cost` (harga
  pokok batch: harga PO, HPP produksi, atau HPP barang saat diterima).
- Buku bantu di bawah saldo gudang, sama seperti Lokasi Rak: jumlah semua batch satu
  barang di satu gudang selalu <= saldo gudang. Sisanya disebut **tanpa batch** (stok
  dari sebelum modul menyala, temuan opname, impor stok) dan dianggap paling tua tanpa
  tanggal kedaluwarsa.
- **Kartu stok batch** (`stock_lot_movements`): setiap perubahan saldo batch dengan
  dokumen asalnya.

## Aturan pencatatan

Semua lewat `StockService::move()` yang memanggil `LotLedger::afterMove()`:

| Dokumen | Batch |
| --- | --- |
| Barang Masuk | Kode & kedaluwarsa per baris; kosong = nomor dokumen (BM-...). Baris rusak masuk ke batch yang sama (saldo karantina). Kode sama dengan kedaluwarsa berbeda ditolak. |
| Penerimaan PO (barang jadi) | Kode = nomor penerimaan, harga pokok = harga PO. Kedaluwarsa bisa dilengkapi di menu Batch. |
| Hasil produksi | Kode = nomor perintah produksi, harga pokok = HPP produksi. |
| Rakit ulang / pengganti pemasok | Kode = nomor dokumen (pengganti: `NOMOR-G<id>`). |
| Barang keluar, pesanan, opname/penyesuaian kurang | Dipotong menurut metode. Batch kedaluwarsa selalu paling akhir untuk stok layak jual. |
| Batal kirim (pengiriman dibatalkan) | Unit kembali ke batch yang tadi dipakai. |
| Retur | Kode batch di baris retur (opsional); kosong = kembali ke batch yang dipakai pengiriman resinya, lalu nomor dokumen retur. |
| Pindah stok | Batch yang keluar dari gudang asal (menurut metode) tiba di gudang tujuan dengan kode, tanggal masuk, kedaluwarsa, dan harga pokok yang sama. |
| Karantina / pengeluaran barang | Bisa memilih batch tertentu (tombol **Karantina** di menu Batch untuk batch kedaluwarsa); pindah saldo layak jual ↔ karantina membawa batch yang sama. Retur pemasok yang ditolak/batal kembali ke batch asalnya. |
| Opname/penyesuaian lebih, impor stok | Tanpa batch. |

Urutan metode (`LotLedger::pickOrder`):

- FIFO: tanpa batch dulu, lalu `received_at` paling lama.
- FEFO: `expiry_date` paling dekat dulu; batch tanpa tanggal (dan stok tanpa batch) sesudahnya, urut FIFO.
- LIFO: `received_at` paling baru dulu; tanpa batch paling akhir.

## HPP dan akuntansi

- `average` (bawaan): tidak berubah dari sebelumnya; `stock_movements.unit_cost` = HPP rata-rata.
- `lot`: `stock_movements.unit_cost` barang keluar = rata-rata tertimbang harga pokok
  batch yang benar-benar terpotong (stok tanpa batch dinilai HPP barang). Sesudah
  setiap mutasi, `products.cost` = rata-rata lapisan batch yang tersisa, jadi nilai
  persediaan (stok × HPP) sama dengan jumlah lapisan. Jurnal otomatis (HPP penjualan,
  persediaan, penyesuaian) membaca `unit_cost` mutasi, jadi ikut otomatis.
  `ProductCost::receive` (penerimaan PO, hasil produksi) tidak memakai rumus rata-rata
  bergerak di mode ini.

## Lokasi Rak

Batch dan lokasi rak adalah dua buku bantu terpisah di bawah saldo gudang (tidak ada
saldo batch per rak). Packing list, Barang Keluar, dan Pindah Stok menampilkan
keduanya: **Lokasi ambil** (urutan rak) dan **Batch ambil** (urutan FIFO/FEFO/LIFO).

## Layar

| Layar | Perubahan |
| --- | --- |
| Master Data › Batch & Kedaluwarsa | Daftar batch, filter status (kedaluwarsa, segera, aman, tanpa tanggal, habis), gudang, Excel, ubah kode/kedaluwarsa, tombol Karantina, detail + kartu stok batch |
| Dasbor | Kartu batch kedaluwarsa / segera kedaluwarsa |
| Barang Masuk | Kode batch + kedaluwarsa per baris (wajib menurut setelan) |
| Retur | Kode batch + kedaluwarsa opsional per baris |
| Packing List | Kolom **Batch ambil** (PDF & Excel kolom terakhir) |
| Barang Keluar / Pindah Stok (draf) | Batch yang akan terpotong / ikut pindah |
| Detail Barang | Saldo per batch, urut menurut metode |
| Pengeluaran / Karantina | Batch asal yang dipilih tampil di dokumen |

## Izin

`lots.view` (Staff Gudang ikut), `lots.manage` (ubah batch + Pengaturan Modul).
Ditambahkan lewat migrasi `2027_01_08_000001_create_stock_lots`. Tidak perlu
menjalankan `RolePermissionSeeder` di server.

## Data lama

Tidak ada pengisian ulang: stok yang ada saat modul menyala tercatat "tanpa batch"
dan dianggap paling tua, jadi FIFO tetap menghabiskannya dulu.
