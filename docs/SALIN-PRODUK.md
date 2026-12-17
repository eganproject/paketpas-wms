# Salin & Terbitkan Produk

Modul berbayar `listing_studio` (`App\Billing\ModuleAccess::LISTING_STUDIO`), menu **Toko Marketplace › Salin Produk**
(`/app/channels/studio`). Izin: `listing-studio.view` (lihat riwayat) dan `listing-studio.publish` (salin, terbitkan, perbarui,
petakan kategori). Migrasi `2027_01_07_000001_create_listing_studio_and_settlements` memberi kedua izin ke Super Admin dan peran
`admin`; **tidak perlu** menjalankan `RolePermissionSeeder` di server.

## Yang bisa dilakukan

1. **Terbitkan dari Paketpas** — produk induk (varian = tier variasi) atau barang tunggal diterbitkan ke satu atau beberapa toko
   Shopee/TikTok Shop sekaligus.
2. **Salin toko A → toko B** — produk toko sumber (dari katalog yang sudah ditarik di Pemetaan SKU) dibaca detailnya lewat API, lalu
   dibuat di toko tujuan. Lintas marketplace (Shopee → TikTok Shop dan sebaliknya) memakai pemetaan kategori.
3. **Perbarui dari master** — produk yang pernah diterbitkan dari Paketpas (`listing_publications`) ditandai "Master berubah" bila
   judul/deskripsi/foto/berat di Paketpas berubah (hash isi), lalu bisa dikirim ulang massal. Harga dan stok tetap lewat sinkron biasa.

## Alur

- **Pilih** sumber, toko tujuan, ubah harga (%), pembulatan, stok awal (stok Paketpas sesuai alokasi / sama dengan sumber / nol),
  langsung tayang atau draf.
- **Periksa** (`POST /admin/channels/studio/prepare`, 10 produk per panggilan): judul dipotong sesuai batas marketplace, berat wajib,
  foto wajib (maks. 9), jumlah tier variasi, kategori + atribut wajib, harga di bawah batas bawah (Harga per Toko) ditolak, HPP
  kosong jadi peringatan. Bila jatah panggilan toko sumber habis, layar mencoba lagi otomatis.
- **Pemetaan kategori** (`listing_category_maps`): kategori sumber (`paketpas:<kategori>` atau `<channel>:<id kategori>`) → kategori
  daun marketplace tujuan + nilai atribut cadangan. Cukup sekali per kategori; atribut yang namanya sama dengan atribut produk sumber
  diisi otomatis.
- **Terbitkan** (`POST /admin/channels/studio/batches`): satu kiriman (`listing_copy_batches`) per toko tujuan, satu baris per
  produk (`listing_copy_items`). Job `ProcessListingCopyBatch` (antrean `channels`, jatah `publish` per toko) memproses
  `channels.listing_studio.per_run` produk lalu menjadwalkan dirinya lagi. Galat permanen → produk "Gagal" dengan pesan; galat
  sementara (batas panggilan, jaringan) → diulang.
- Hasil terbit langsung tercatat di `channel_listings` (terpetakan manual ke SKU Paketpas) sehingga stok dan harga ikut sinkron.
  Produk yang sudah pernah diterbitkan ke toko yang sama dilewati (tidak dobel).

## Catatan API

Endpoint yang dipakai (belum diuji di sandbox; uji dulu sebelum dipakai klien):

- Shopee v2: `product/get_category`, `product/get_attribute_tree` (cadangan `get_attributes`), `media_space/upload_image`,
  `logistics/get_channel_list`, `product/add_item`, `product/init_tier_variation`, `product/update_item`,
  `product/get_item_base_info`, `product/get_model_list`. Merek dikirim "NoBrand" (id 0).
- TikTok Shop 202309: `GET /product/202309/categories`, `.../categories/{id}/attributes`, `POST /product/202309/images/upload`,
  `POST /product/202309/products`, `GET /product/202309/products/{id}`, `POST /product/202309/products/{id}/partial_edit`.

Foto dari URL luar hanya https, bukan alamat lokal/IP, maks. 5 MB, tanpa redirect (`ImageFetcher`). Foto yang sudah diunggah
disimpan di cache 7 hari per toko supaya tidak diunggah ulang.
