# Picking Gelombang (batch picking)

Modul opsional `batch_picking` (`ModuleAccess::BATCH_PICKING`, Pengaturan Modul:
**Picking Gelombang**). Menu **Stasiun Gudang › Picking Gelombang**. Mati = menu,
halaman, dan slot di QC Kemas hilang; QC Kemas berjalan seperti biasa.

## Alur

```
Pesanan siap kemas ──▶ Buat gelombang ──▶ Ambil (HP) ──▶ Sortir ke slot ──▶ QC Kemas ──▶ Serah Terima
                       pilih N resi        urut jalur rak   scan barang →      scan resi
                       slot 1 = paling     scan rak + barang  "Slot 7"         (slot tampil)
                       mendesak
```

1. **Buat gelombang** (`pick-batches.create`). Yang tampil hanya resi yang
   belum mulai dikemas (`ShipmentOrder::notStarted`), stoknya **siap**
   (`stock_status = siap` dari OrderPlanner), di gudang terpilih, dan tidak sedang di
   gelombang aktif atau sudah lengkap tersortir. Saring per batas kirim,
   marketplace, kurir, cari resi/SKU; "Pilih N teratas" mengambil yang paling
   mendesak. Batas per gelombang: setelan `picking.max_orders` (bawaan 30).
   Slot sortir dibagi menurut urgensi (prioritas, batas kirim, waktu bayar).
2. **Daftar ambil** dibentuk sekali saat gelombang dibuat: isi semua resi
   (paket dipecah jadi barang isinya) dijumlahkan per barang, lalu dibagi ke
   rak lewat `LocationLedger::suggest()` (urutan ambil yang sama dengan
   pemotongan stok saat Serah Terima), diurutkan sepanjang jalur
   (`pick_sequence`, lalu kode). Sisa yang belum di rak tampil "Belum di rak".
   Tanpa modul Lokasi Rak dipakai teks Lokasi Rak di master barang.
3. **Ambil** (`pick-batches.pick`, layar HP). Kartu besar "Ambil di A-01-02 ·
   KAOS-01 × 5". Satu kolom scan menerima label QR lokasi (menandai rak tempat
   picker berdiri) dan barcode/SKU barang. Tidak bisa ambil lebih dari kebutuhan
   (kenaikan bersyarat di database, aman dari scan ganda). Tombol "Tidak ada /
   kurang" mencatat kekurangan; "Ulangi" mengosongkan satu baris. Setelan
   `picking.require_location_scan`: barang ditolak sebelum rak yang benar discan.
   Semua baris selesai → tahap sortir otomatis; "Selesai ambil" memaksa lanjut
   dan sisa dicatat kurang.
4. **Sortir**. Scan barang dari troli, layar menyebut slot pesanan yang butuh
   (slot terkecil dulu). Pesanan batal/terkirim dilewati. Tidak bisa membagi
   lebih dari yang diambil. Slot yang lengkap ditandai siap QC Kemas.
   Semua slot lengkap tanpa sisa → gelombang selesai sendiri; "Selesaikan
   gelombang" menutupnya lebih awal (pesanan belum lengkap kembali ke antrean
   biasa dan bisa masuk gelombang lain).
5. **QC Kemas** tetap pintu verifikasi: scan resi menampilkan **Slot N** dari
   gelombang. Bawaan packer tetap scan ulang barang. Setelan
   `picking.sorted_counts_as_scanned`: barang yang sudah lengkap tersortir
   langsung tercentang, cukup scan resi.

**Stok tidak bergerak** selama picking dan sortir. Stok gudang dan rak tetap
berkurang saat Serah Terima seperti sebelumnya. Barang sisa (pesanan batal,
kekurangan pesanan lain) tampil sebagai "Sisa, kembalikan ke rak".

## Data

| Tabel | Isi |
| --- | --- |
| `pick_batches` | kode `PG-YYYYMM-NNNN`, gudang, status `picking`/`sorting`/`done`/`cancelled`, pembuat, picker, penyortir |
| `pick_batch_orders` | resi di gelombang + nomor slot + `sorted_at` |
| `pick_batch_lines` | isi tiap resi (barang nyata) + `sorted_quantity` |
| `pick_batch_items` | daftar ambil: barang × lokasi, urutan, `picked_quantity`, `short_quantity` |

Logika di `App\Picking\BatchPicker`, halaman di `PickBatchController`,
tes di `tests/Feature/Admin/PickBatchTest.php`.

## Izin

`pick-batches.view`, `pick-batches.create` (buat & batalkan), `pick-batches.pick`
(ambil & sortir). Ditambahkan lewat migrasi `2027_01_08_000001_create_pick_batches`
(Admin dan Staff Gudang mendapat ketiganya). Tidak perlu menjalankan
`RolePermissionSeeder` di server. Setelan modul diubah oleh pemegang `settings.update`.

## Hubungan dengan modul lain

- **Lokasi Rak**: sumber rak dan urutan jalur. Bila urutan ambil berubah (mis.
  FIFO/FEFO per batch nanti), cukup ubah `LocationLedger` (`suggest` dan
  `pickOrder`); daftar ambil gelombang baru ikut.
- **Multi Gudang**: satu gelombang = satu gudang (gudang pengirim pesanan).
- **Pembatalan marketplace**: resi batal dilewati saat sortir dan dihitung di
  "Pesanan batal"; barangnya jadi sisa.
