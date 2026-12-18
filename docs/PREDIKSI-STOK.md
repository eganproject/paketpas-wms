# Prediksi Restock & Stok Mati

Modul berbayar `stock_forecast` (`App\Billing\ModuleAccess::STOCK_FORECAST`), izin `stock-forecast.view`
dan `stock-forecast.export`. Halaman: **Laporan › Prediksi Stok** (`/app/reports/forecast`,
`App\Http\Controllers\Admin\StockForecastController`). Mesin hitung: `App\Inventory\Forecast\StockForecaster`
(enam kueri berkelompok, ribuan barang tetap enam kueri) dan `ForecastRow`.

Laporan Restock (`/app/reports/restock`) tetap ada untuk semua paket; modul ini menambahkan waktu tunggu
pemasok, per gudang, tanggal habis, draf PO sekali klik, dan stok mati.

## Setelan (Pengaturan Modul › Prediksi Restock & Stok Mati)

| Kunci | Bawaan | Arti |
|---|---|---|
| `stock_forecast.lookback_days` | 30 | Rata-rata penjualan per hari dihitung dari N hari terakhir |
| `stock_forecast.lead_time_days` | 7 | Waktu tunggu pemasok (PO dikirim sampai barang tiba) |
| `stock_forecast.safety_days` | 3 | Stok pengaman, dalam hari penjualan |
| `stock_forecast.cover_days` | 14 | Sekali pesan untuk kebutuhan N hari |
| `stock_forecast.dead_days` | 60 | Stok mati bila tidak laku N hari |

## Rumus

- **Terjual** = barang keluar lewat dokumen Barang Keluar, saldo layak jual, dikurangi yang kembali atas
  dokumen yang sama (paket batal). Opname, penyesuaian, pindah stok, karantina bukan penjualan.
  Paket bundling tidak dihitung sendiri (penjualannya tercatat sebagai barang isinya).
- **Laju** = terjual ÷ `lookback_days`. Bila rata-rata 7 hari terakhir lebih tinggi, laju = nilai tengah
  keduanya (lonjakan cepat terbaca, penurunan sesaat tidak membuat terlambat pesan).
- **Tersedia** = stok − terikat pesanan (dokumen barang keluar draf/tertunda). **Masuk** = sisa PO terbuka
  (draf ikut, supaya tidak dipesan dua kali; butuh modul Pembelian) + rencana produksi terbuka (modul Produksi).
- **Habis dalam** = tersedia ÷ laju. **Pesan paling lambat** = tanggal habis − (waktu tunggu + pengaman).
- **Status**: Habis (tersedia ≤ 0 dan barang bergerak/punya minimum) › Pesan sekarang (habis dalam ≤ waktu
  tunggu + pengaman, atau ≤ stok minimum) › Pesan minggu ini (≤ itu + 7 hari) › Aman › Tidak bergerak.
  Bila kekurangannya sudah tertutup barang masuk: Sudah dipesan.
- **Saran pesan** = max(laju × (waktu tunggu + pengaman + cover), stok minimum + 1) − tersedia − masuk.
- **Stok mati** = stok > 0 dan tidak terjual ≥ `dead_days` hari (barang yang belum pernah laku dihitung dari
  tanggal dibuat). Barang nonaktif ikut di tab Stok Mati. Nilai tertahan = stok × HPP (butuh `fields.cost`).

## Per gudang

Bila modul Multi Gudang terbuka dan ada > 1 gudang aktif, halaman menampilkan pilihan gudang: stok dari
`warehouse_stocks`, penjualan/terikat/PO/produksi dari kolom `warehouse_id` dokumennya (kosong = gudang
default). Stok minimum barang berlaku untuk total semua gudang, jadi per gudang hanya laju jual yang dipakai. Draf PO dari halaman ini memakai gudang yang dipilih sebagai gudang tujuan.

## Terhubung ke

- **Buat draf PO** (izin `purchase-orders.create`, modul Pembelian): barang dicentang dipecah per pemasok
  langganan lewat `RestockPlanner::draftProducts`, disambung ke draf otomatis pemasok + gudang yang sama.
- **Restock Otomatis** (`auto_restock`): bila modul ini terbuka, memakai status & saran prediksi (lihat
  `docs/OTOMATISASI.md`).
- **Laporan harian** (`daily_report`): bagian "Prediksi stok: pesan hari ini" dan ringkasan stok mati.
