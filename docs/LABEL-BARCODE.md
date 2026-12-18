# Label Barcode & QR (SKU dan Lokasi Rak)

## Label barang (`/app/products/labels`)

- **Jenis kode**: QR (kamera HP, scanner 2D) atau **barcode garis Code 128** (scanner laser/CCD murah).
- **Isi kode**: SKU, atau **barcode pabrik** (kolom barcode barang, EAN/UPC). Barang tanpa barcode tetap memakai SKU.
  Layar scan mencari barcode lalu SKU, jadi keduanya terbaca.
- Ukuran sama seperti sebelumnya (A4 40/21, thermal 50×30, 40×30, 33×15 2/3 kolom). Label 33×15 sempit untuk barcode garis:
  SKU lebih dari ±10 karakter lebih aman sebagai QR.
- Massal: pilih barang di daftar Barang (atau seluruh hasil saringan) lalu Cetak Label. Maksimal 1.000 label sekali cetak.

## Label lokasi rak (`/app/locations` › Cetak Label)

- Jendela pilih **jenis kode** (QR / barcode garis) dan **ukuran**: thermal 100×75, 100×50, **50×30**, **75×50**,
  A4 2×4, **A4 2×7** (strip tepi rak), **A4 3×7** (bin). Pilihan terakhir diingat di peramban.
- Massal: centang lokasi, atau tanpa centang = semua hasil saringan.

## Teknis

- `App\Support\Barcode128`: Code 128 set B dengan pemadatan deret angka ke set C; pola dicek identik dengan pustaka
  python-barcode dan dibaca balik di `tests/Unit/Barcode128Test.php`. Gambar PNG di `storage/app/barcode-cache`.
- Teks beraksen tidak bisa jadi Code 128: label itu otomatis tetap QR.
