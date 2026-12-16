# Bahan Baku, Pembelian, Produksi, Akuntansi

Empat modul opsional (dijual per paket lewat `App\Billing\ModuleAccess`):

| Kode | Menu | Hak akses | Butuh |
|---|---|---|---|
| `materials` | Produksi & Pembelian › Bahan Baku | `materials.*`, `material-adjustments.*` | - |
| `purchasing` | Produksi & Pembelian › Pembelian | `purchase-orders.*`, `purchase-bills.*` | - |
| `production` | Produksi & Pembelian › Produksi | `boms.*`, `production-orders.*` | `materials` |
| `accounting` | Keuangan | `accounts.*`, `journals.*`, `financial-reports.*` | - |

Laporan **Nilai Persediaan & HPP** (`inventory-valuation.view`, Laporan Stok) selalu ada; tab bahan baku dan HPP per barang muncul bila modulnya menyala.

Menutup modul tidak menghapus data. Begitu dibuka lagi, semuanya kembali.

## Bahan baku
- Tabel sendiri (`materials`, `material_movements`), jumlah desimal 3 angka, satuan bebas (m, yard, kg, liter, pcs, …). `products.stock` (integer, dipakai sinkron marketplace) tidak disentuh.
- Stok awal, opname, rusak, hilang lewat **Penyesuaian Bahan**. Stok tidak boleh minus.
- HPP bahan = rata-rata bergerak (`materials.cost`), diperbarui setiap bahan masuk dengan harga.

## Multi gudang
Mengikuti `docs/MULTI-GUDANG.md`:
- Saldo bahan per gudang di `material_stocks`; `materials.stock` = jumlah semua gudang. Harga rata-rata satu untuk semua gudang. Selisih total vs jumlah gudang dibukukan ke gudang default (sama seperti barang jadi).
- Penyesuaian Bahan memilih gudang. Alasan **Pindah gudang** (`to_warehouse_id`) memindah bahan antar gudang dengan harga rata-rata yang sama (tanpa jurnal karena nilainya tetap).
- PO punya **gudang tujuan**; tiap penerimaan boleh ke gudang lain. Barang Masuk otomatis memakai gudang penerimaan.
- Perintah produksi punya **gudang produksi**: bahan diambil dari gudang itu (stok gudang lain tidak dihitung) dan hasil bagus/reject masuk ke gudang itu.
- Pilihan gudang hanya tampil bila ada lebih dari satu gudang aktif; modul Multi Gudang mati = semuanya di gudang default.

## Pembelian
`Draft → Dipesan → Diterima sebagian → Diterima` (atau `Ditutup` bila sisa tidak ditunggu, `Batal` bila belum ada penerimaan).

- Satu PO boleh berisi bahan baku dan barang jadi.
- **Terima barang**: bahan langsung masuk stok bahan dengan harga PO. Barang jadi dibuatkan **Barang Masuk** otomatis (langsung diposting, `inbounds.purchase_receipt_id`) dan HPP barang jadi ikut rata-rata bergerak. Izin `purchase-orders.receive` adalah titik persetujuannya. Barang Masuk ini dicatat eceran (tanpa QR koli); kalau barang perlu dilacak per koli, terima lewat menu Barang Masuk biasa.
- **Tagihan** hanya untuk barang yang sudah diterima dan belum ditagih, dengan harga PO; ongkir, pajak, diskon di kepala tagihan. Pembayaran sebagian boleh. Pembayaran bisa dibatalkan; tagihan bisa dibatalkan bila tidak ada pembayaran aktif (barangnya bisa ditagih ulang).

## Produksi
`Rencana → Sedang Diproduksi (WIP) → Selesai` (atau `Dibatalkan`).

- **Resep (BOM)**: satu per barang jadi, bahan untuk N pcs, biaya lain per pcs (ongkos jahit dll).
- **Rencana**: bahan dihitung otomatis dari resep, boleh diubah manual.
- **Mulai**: bahan keluar dari stok bahan dengan HPP saat itu = nilai WIP. Bahan tambahan bisa dikeluarkan di tengah jalan.
- **Selesai**: isi jumlah bagus dan reject per barang, sisa bahan yang kembali dan scrap per bahan (kembali + scrap ≤ keluar). Sisa kembali masuk stok bahan dengan harga keluarnya. Scrap dicatat sebagai bahan terpakai.
- **HPP hasil** = (nilai bahan terpakai termasuk scrap + biaya tambahan) / jumlah bagus, dibagi antar barang jadi menurut HPP standar resepnya. Reject masuk **Stok Karantina** dengan nilai HPP per unit hasil (di jurnal mengurangi rugi produksi). Bila tidak ada yang bagus, seluruh biaya jadi beban rugi produksi.
- **Batal** saat WIP: semua bahan kembali ke stok bahan.

## Akuntansi
- Bagan akun bawaan dibuat otomatis (`App\Accounting\AccountChart::DEFAULTS`, kunci `system_key`). Akun sistem tidak bisa ganti tipe atau dinonaktifkan.
- **Jurnal otomatis** (`App\Accounting\AutoJournal`) per dokumen dan tujuan (`purpose`), selalu dibangun ulang dari keadaan dokumen sehingga aman diulang:
  - Barang masuk tanpa PO → persediaan barang vs akun lawan pilihan klien di **Pengaturan Modul > Akuntansi** (`accounting.inbound_counter_account`): Ekuitas Saldo Awal Persediaan (3-9100, bawaan) atau Utang Usaha Lain-lain (2-1800). Mengganti pilihan menjurnal ulang semua barang masuk lama. Dulu dijurnal ke Barang Diterima Belum Ditagih (menggantung karena tidak pernah ditagih); saldo lama itu dipindah otomatis oleh `accounting:catch-up` sesudah pembaruan.
  - Barang keluar/retur/opname/penyesuaian/pemusnahan → persediaan barang vs HPP / selisih persediaan.
  - Penjualan (barang keluar terposting) → piutang marketplace atau piutang usaha vs penjualan.
  - Retur pesanan marketplace (penerimaan retur yang terhubung ke resi terkirim) → Retur Penjualan (4-1100, kontra pendapatan) vs piutang marketplace, sebanding unit yang kembali; total semua retur satu resi tidak melebihi nilai penjualannya.
  - Penerimaan PO → persediaan vs barang diterima belum ditagih (GRNI). Tagihan → GRNI + ongkos angkut + PPN masukan vs utang usaha (diskon ke potongan pembelian). Pembayaran → utang usaha vs kas.
  - Produksi mulai → WIP vs persediaan bahan; selesai → persediaan barang + rugi produksi vs WIP + utang biaya produksi (biaya tambahan). Unit cacat (karantina) ikut dinilai HPP hasilnya dan mengurangi rugi produksi, supaya akun persediaan sama dengan laporan nilai persediaan; bila dibuang, nilainya jadi beban selisih persediaan.
- **Jurnal umum** untuk transaksi di luar sistem (modal, sewa, listrik, penyusutan). Bisa dibatalkan; jurnal otomatis hanya berubah lewat dokumennya.
- **Jurnal Ulang** (`journals.create`) membuat ulang semua jurnal otomatis termasuk gaji (disetujui/dibayar).
- **Penyusul otomatis**: `php artisan accounting:catch-up` (terjadwal tiap 5 menit, juga dijalankan di antrean saat saklar Akuntansi diubah dari dashboard pemilik). Klien yang modul Akuntansinya baru terbuka (saklar pemilik, ganti paket, langganan aktif lagi) dijurnal ulang sekali; saat tertutup, tandanya (`app_settings.accounting.journals_synced_at`) dihapus supaya dokumen selama tertutup ikut dijurnal ketika dibuka lagi.
- Laporan: Laba Rugi (periode), Neraca dan Neraca Saldo (per tanggal), buku besar per akun.
- Modul lain bisa memakai `App\Accounting\JournalPoster::post($dokumen, $tanggal, $keterangan, $baris, $purpose)`; tidak melakukan apa-apa bila modul Akuntansi mati.

## Data sensitif
- HPP bahan, nilai WIP, HPP resep, dan biaya bahan produksi masuk grup `fields.cost` (lihat `app/Modules/Definitions/Products.php`).
- `inventory-valuation.view` butuh `fields.cost`; laporan keuangan, jurnal, dan bagan akun butuh `fields.cost` dan `fields.profit` (`App\Access\PermissionDependencies`).
- Harga beli di PO dan tagihan tetap terlihat oleh pengguna yang punya izin modul Pembelian: di halaman `admin.purchase-orders.*` dan `admin.purchase-bills.*`, kolom `unit_price` tidak ikut disembunyikan izin harga jual (`ViewDataSerializer`).
