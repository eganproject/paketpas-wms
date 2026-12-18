# Laba per Pesanan Marketplace

Menu **Laporan Penjualan › Laba per Pesanan** (`/app/channels/profit`), fitur inti (izin `channels.view` +
`fields.selling_price`; HPP, laba, margin, saringan untung/rugi, dan laba per SKU hanya untuk `fields.cost` + `fields.profit`).

## Rumus (`App\Channels\OrderProfitCalculator`)

    laba = penjualan − potongan marketplace − ongkir ditanggung penjual − voucher penjual − biaya lain − HPP

| Komponen | Urutan sumber |
|---|---|
| Penjualan | Σ harga asli × jumlah − diskon baris (atau subtotal pesanan bila baris tanpa harga) |
| Potongan | isian manual → rincian dana marketplace (komisi, layanan, transaksi, afiliasi) → perkiraan % Ringkasan Bisnis |
| Ongkir | isian manual → rincian dana marketplace → 0 |
| Voucher | isian manual → `voucher_from_seller` Shopee → 0 (diskon per barang sudah masuk penjualan) |
| Dana | dana cair Rekonsiliasi Dana (`payout_amount`) → dana seharusnya (`settlement_amount`) |
| Biaya lain | isian manual → sisa `penjualan − dana − potongan − ongkir − voucher` (penyesuaian) → 0 |
| HPP | HPP satuan yang dicatat saat pesanan masuk (paket = isinya); satu baris kosong = laba kosong |

Bila dana diketahui dan tidak ada isian manual, laba = dana − HPP. Sumber: Isian manual, Dana cair, Data marketplace, Perkiraan.

## Ringkasan (`App\Channels\ProfitReport`)

- **Per SKU**: potongan/ongkir/voucher/biaya lain pesanan dibagi ke barisnya menurut porsi penjualan (atau unit bila harga
  kosong); SKU paling rugi di atas, SKU tanpa HPP di bawah. Halaman memuat 300 SKU, Excel semuanya. SKU toko yang belum
  dipetakan tampil dengan tanda "Belum dipetakan".
- **Per toko** dan saringan **Rugi / Untung / HPP kosong** pada daftar pesanan.
- **Unduh Excel** (`/admin/channels/profit/export`): lembar Per Pesanan, Per SKU, Per Toko; kolom HPP/laba/potongan dibuang
  bagi yang tidak berizin.

## Perbaikan data (migrasi 2027_01_08_000002)

Dulu `unit_price` baris pesanan marketplace berisi harga setelah diskon padahal `discount_amount` juga dikurangkan, sehingga
diskon terpotong dua kali (laba dan omzet Ringkasan Bisnis terlalu kecil). Kini `unit_price` = harga asli; migrasi
membetulkan baris lama dan `shipment_order_items.amount` turunannya.
