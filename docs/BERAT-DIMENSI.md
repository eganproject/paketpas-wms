# Berat, Dimensi, Volume (CBM) & Kapasitas Rak

Data berat dan ukuran barang dipakai untuk total berat & volume dokumen, perkiraan
berat paket pesanan, kapasitas rak, dan Salin Produk ke marketplace.

## Data master (per barang / varian)

| Kolom | Arti |
| --- | --- |
| `weight_grams` | Berat satu satuan dasar dengan kemasan (gram) |
| `length_cm`, `width_cm`, `height_cm` | Ukuran satu satuan (cm, bilangan bulat seperti di Shopee/TikTok) |
| `carton_weight_grams` | Berat satu koli penuh (gram) |
| `carton_length_cm`, `carton_width_cm`, `carton_height_cm` | Ukuran luar satu koli (cm) |

- Diisi di **Tambah/Ubah Barang** (kartu Berat & Ukuran), di **tabel variasi**
  (centang "Tampilkan kolom berat & ukuran", plus Atur sekaligus), dan lewat
  **Import Excel** (judul kolom sama dengan Unduh Excel, jadi berkas bisa
  diimport ulang).
- Kolom yang tidak dikirim/tidak ada di berkas tidak diubah; dikirim kosong atau 0
  berarti dihapus.
- Ukuran koli hanya bisa diisi bila **Isi per Koli** diisi. Koli tanpa berat/ukuran
  sendiri diperkirakan dari isi × ukuran per satuan.
- Paket bundling: berat & ukuran sendiri opsional; kosong berarti jumlah dari isinya.

## Hitungan (`App\Support\Measure`)

- Volume per satuan = P × L × T ÷ 1.000.000 (m³ / CBM).
- Berat volumetrik = P × L × T (cm) ÷ **pembagi** (bawaan 6000), dalam kg.
- Berat tagih kurir = yang lebih besar antara berat asli dan berat volumetrik.
- Baris dokumen: koli utuh memakai berat & ukuran koli, sisanya (pcs lepas) per
  satuan. Barang Masuk memakai jumlah koli yang dicatat; PO dan Pindah Stok memecah
  jumlah menjadi koli utuh + sisa; Pesanan dan Barang Keluar dihitung per satuan.
- Baris tanpa data tidak ditebak: dihitung "belum lengkap" dan layar memberi
  catatan bahwa totalnya masih kurang.

## Di mana tampil

| Layar | Isi |
| --- | --- |
| Detail Barang | Berat & ukuran per satuan dan per koli, volume, volumetrik |
| Barang Masuk, PO (barang jadi), Pindah Stok, Barang Keluar | Kartu total berat, volume, volumetrik, berat tagih |
| Pesanan (panel detail) | Perkiraan berat paket (belum termasuk kardus/bubble wrap) |
| Lokasi Rak | Kolom Terisi (%), stat "hampir penuh", rincian di detail lokasi |
| Salin Produk | Berat & ukuran ikut terisi otomatis dari master |

## Pengaturan Modul

Barang & Stok:
- `products.volume_unit`: `cbm` (m³), `liter`, `cm3`, `cft` (ft³). Hanya tampilan.
- `products.weight_unit`: `kg`, `gram`, `ton`. Hanya tampilan.
- `products.volumetric_divisor`: bawaan 6000 (JNE, J&T, SiCepat, SPX); kargo
  sering 4000/5000.

Lokasi Rak:
- `locations.capacity_mode`: `warn` (bawaan, tetap simpan + peringatan) atau
  `block` (tolak putaway/pindah rak yang melebihi kapasitas).

## Kapasitas rak (`App\Locations\LocationCapacity`)

- `warehouse_locations.max_cbm` dan `max_weight_kg`, kosong = tanpa batas. Di form
  lokasi diisi dalam satuan tampilan dan disimpan dalam m³/kg.
- Isi rak = saldo lokasi (layak jual + karantina) × ukuran per satuan (atau ukuran
  koli ÷ isi per koli bila ukuran satuan kosong). Persen = yang paling penuh antara
  volume dan berat. Barang tanpa ukuran ditandai `*` (isi belum terhitung penuh).
- Saran putaway (antrean, form, scan) melewati rak yang tidak muat dan mengusulkan
  rak simpan/ambil lain yang masih muat (zona sama didahulukan, lalu urutan jalur).
