# Multi Gudang

Modul opsional `multi_warehouse` (didaftarkan di `App\Billing\ModuleAccess`).
Stok tiap barang dicatat per gudang; total stok barang tetap ada di
`products.stock` / `products.damaged_stock` sebagai jumlah semua gudang.

## Data

| Tabel | Isi |
| --- | --- |
| `warehouses` | Gudang per tenant. Tepat satu `is_default`. "Gudang Utama" (kode `UTAMA`) dibuat otomatis oleh migrasi dan oleh `Warehouse::default()` bila belum ada. |
| `warehouse_stocks` | Saldo layak jual (`stock`) dan karantina (`damaged_stock`) per barang per gudang. |
| `warehouse_id` | Ada di `inbounds`, `outbounds`, `return_receipts`, `stock_adjustments`, `stock_opnames`, `damaged_disposals`, `product_imports`, `shipment_orders`, `stock_movements`. Kosong saat dibuat = gudang default (trait `BelongsToWarehouse`). |
| `stock_movements.warehouse_balance_after` | Saldo gudang setelah mutasi, di samping `balance_after` (saldo total). |
| `channel_accounts.stock_warehouse_id` | Sumber stok yang dikirim ke toko. Kosong = total semua gudang. |
| `stock_transfers`, `stock_transfer_items` | Dokumen pindah stok antar gudang. |

Migrasi memindahkan semua data lama ke gudang default tiap tenant: saldo
barang jadi saldo Gudang Utama, semua dokumen dan mutasi lama diberi
`warehouse_id` gudang itu.

## Aturan

- **Satu pintu stok.** Semua perubahan stok lewat `StockService::move()`,
  yang mengunci baris barang lalu baris gudang, menolak saldo minus di total
  maupun di gudang, dan menulis mutasi dengan `warehouse_id`. Gudang diambil
  dari dokumennya (pindah stok: gudang asal untuk keluar, tujuan untuk masuk).
- **Selisih ke gudang default.** Bila `products.stock` berubah tanpa lewat
  `move()` (kode lama, impor), selisih terhadap jumlah semua gudang dianggap
  milik gudang default. Dipakai di `move()` dan `WarehouseStock::breakdown()`,
  jadi saldo per gudang selalu berjumlah sama dengan total.
- **Pindah stok satu langkah.** Draf bisa diubah; saat diproses stok langsung
  keluar dari gudang asal dan masuk ke gudang tujuan pada saat yang sama.
  Tidak ada status "dalam perjalanan" (alasan: klien saat ini memindah barang
  dalam hari yang sama; status perjalanan menambah satu langkah scan dan
  stok yang "hilang" dari dua gudang). Bisa ditambah kemudian tanpa mengubah
  data lama. Hanya barang biasa (bukan paket) dan hanya stok layak jual.
- **Gudang pengirim pesanan** (`WarehouseAssigner`), dipilih saat pesanan toko
  jadi pesanan gudang:
  1. modul mati atau hanya satu gudang → gudang default;
  2. toko punya sumber stok gudang tertentu yang aktif → gudang itu;
  3. gudang aktif pertama (default dulu, lalu urut nama) yang stok bebasnya
     cukup untuk seluruh pesanan (isi paket dipecah);
  4. tidak ada yang cukup → gudang default.
  Langkah 3 bisa dimatikan klien di Pengaturan Modul (`warehouses.auto_assign`,
  `app/Modules/Definitions/Warehouses.php`); pesanan lalu masuk ke gudang default.
  Admin bisa memindah gudang pengirim manual di Pesanan selama barang keluar
  belum diproses.
- **Stok ke toko.** Toko bersumber "total" mendapat stok bebas semua gudang;
  toko bersumber gudang tertentu mendapat
  `min(stok bebas total, stok gudang − barang keluar terbuka gudang itu − pesanan menunggu gudang itu)`.
  Alokasi/buffer stok (`StockAllocator`) dibagi hanya di antara toko yang
  sumbernya sama.
- **Dokumen per gudang.** Barang masuk, penjualan manual, retur (retur
  marketplace ikut gudang pengirim pesanannya), penyesuaian, stock opname
  (stok sistem = saldo gudang itu), dan barang karantina semua memilih gudang.
  Pilihan gudang hanya tampil bila ada lebih dari satu gudang aktif.
- **Impor stok barang** (`product_imports`) menetapkan saldo di gudang
  dokumen impor (default bila tidak dipilih).
- **Modul mati.** `Warehouse::options()` hanya berisi gudang default,
  validasi hanya menerima gudang default, halaman Gudang dan Pindah Stok
  ditutup, sumber stok toko dianggap total. Data gudang lain tetap tersimpan.

## Izin

`warehouses.view`, `warehouses.manage`, `transfers.view`, `transfers.create`,
`transfers.post`. Admin mendapat semua; staf gudang mendapat lihat gudang dan
semua izin pindah stok.

## Rencana lanjutan

- Scan QR koli di layar pindah stok (setelah modul koli masuk): `cartons.warehouse_id`
  diperbarui dan kejadian koli `transferred` dicatat dengan referensi dokumen pindah stok.
- Lokasi rak: sudah ada, lihat [LOKASI-RAK.md](LOKASI-RAK.md). Batch/kedaluwarsa belum ada.
