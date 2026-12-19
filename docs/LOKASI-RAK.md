# Lokasi Rak

Modul opsional `bin_locations` (Pengaturan Modul: **Lokasi Rak**). Memberi kode lokasi
rak/bin di setiap gudang dan mencatat stok per lokasi. Mati = semua layar dan
pencatatan lokasi diam; stok gudang tetap berjalan seperti biasa.

## Konsep

- **Master lokasi** (`warehouse_locations`): kode unik per gudang (mis. `A-01-02`),
  zona, nama, jenis (penyimpanan, ambil, staging, karantina), urutan jalur ambil,
  aktif/nonaktif. Lokasi yang pernah dipakai dinonaktifkan, bukan dihapus.
  Lokasi yang masih berisi tidak bisa dinonaktifkan atau dihapus.
- **Stok per lokasi** (`location_stocks`) adalah buku bantu di bawah stok gudang
  (`warehouse_stocks`): jumlah semua lokasi selalu <= saldo gudang. Sisanya disebut
  **belum ditempatkan** dan muncul di antrean Putaway.
- **Kartu stok lokasi** (`location_movements`): setiap perubahan saldo lokasi,
  dengan referensi dokumen asalnya.
- **Putaway & Pindah Rak** (`location_moves` + `location_move_items`): dokumen
  satu langkah (langsung berlaku) untuk menaruh barang yang belum ditempatkan ke rak
  atau memindahkan antar rak di satu gudang. Kode `LOK-YYMM-NNNN`.

## Aturan pencatatan

Semua lewat `StockService::move()` yang memanggil `LocationLedger::afterMove()`:

- Barang masuk **dengan** lokasi: saldo lokasi bertambah. **Tanpa** lokasi: masuk
  antrean Putaway (belum ditempatkan).
- Barang keluar (pesanan, barang keluar manual, pindah gudang, barang rusak, dll.)
  tanpa lokasi: dipotong dari rak menurut **urutan lokasi ambil** (setelan
  `locations.pick_strategy`: stok paling sedikit dulu / urutan jalur / stok paling
  banyak dulu); bila rak tidak cukup, sisanya diambil dari stok yang belum
  ditempatkan. Keluar dengan lokasi tertentu memotong lokasi itu.
- Opname per rak (cakupan **Satu rak (master lokasi)**): saldo tercatat diambil dari
  rak itu, selisihnya dibukukan di rak itu.
- Penjaga: bila saldo rak melebihi saldo gudang (mis. modul sempat mati lalu stok
  bergerak), kelebihannya dipangkas otomatis saat gerakan berikutnya.

## Layar yang terdampak

| Layar | Perubahan |
| --- | --- |
| Master Data > Lokasi Rak | Daftar, tambah, buat massal (zona/rak/level/bin), cetak label QR (PDF), Excel, detail isi rak + riwayat |
| Transaksi Stok > Putaway & Pindah Rak | Antrean putaway (simpan langsung per baris atau massal), riwayat, form pindah |
| Barang Masuk | Kolom lokasi per baris (scan/pilih); wajib bila setelan `locations.require_inbound` menyala |
| Packing List | Kolom **Lokasi ambil** + urut per lokasi (bila gudang jelas); ikut di PDF & Excel (kolom terakhir) |
| Barang Keluar, Pindah Stok (draf) | Saran rak ambil per barang |
| Stok Opname | Cakupan per rak dari master lokasi |
| Detail Barang | Saldo per lokasi rak |
| Cari data (Ctrl K) | Cari kode lokasi |

## Izin

`locations.view`, `locations.manage`, `location-moves.view`, `location-moves.create`.
Ditambahkan lewat migrasi `2027_01_06_000001_create_warehouse_locations` (Admin
mendapat semua, Staff Gudang mendapat lihat lokasi + putaway/pindah). Tidak perlu
menjalankan `RolePermissionSeeder` di server.

## Data lama

Kolom teks `products.location` (Lokasi Rak di master barang) dibaca sekali oleh
migrasi: tiap teks menjadi lokasi di gudang utama dan stok gudang utama barang itu
ditempatkan di sana (riwayat: "Saldo awal dari Lokasi Rak di master barang").
Kolomnya tetap ada untuk keterangan.

## Batch & kedaluwarsa

Saldo per batch (FIFO/FEFO/LIFO) adalah buku bantu terpisah, lihat
[BATCH-KEDALUWARSA.md](BATCH-KEDALUWARSA.md). Packing list menampilkan Lokasi ambil
dan Batch ambil berdampingan.

## Kapasitas rak

Batas CBM/kg per rak, persen terisi, dan saran putaway yang melewati rak penuh: lihat
[BERAT-DIMENSI.md](BERAT-DIMENSI.md).
