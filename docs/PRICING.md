# Harga per channel

Tahap 4. Paketpas menyimpan harga jual per SKU dan mengirimnya ke toko
Shopee dan TikTok Shop. Semua data milik tenant (`tenant_id`).

## Dari mana harga datang

1. **Harga dasar**: `products.base_price`, satu per SKU per tenant.
2. **Aturan** (`channel_price_rules`), tiga lingkup, yang paling khusus
   menang: toko (`account:{id}`), channel (`channel:shopee`), default.
   Isinya markup persen, tambahan nominal, pembulatan (kelipatan, mode
   naik/terdekat/turun) dan margin minimum.
3. **Override** (`channel_price_overrides`): harga tetap untuk satu SKU di
   satu toko. Override mengalahkan aturan.

Hitungan: `dasar × (1 + markup%) + nominal`, dibulatkan ke kelipatan,
lalu ke satuan mata uang (IDR tanpa desimal). Mata uang toko diambil dari
region toko (`config/channels.php` → `pricing.currency_by_region`).

## Batas bawah

`batas = ceil(HPP × (1 + margin minimum%))`. Margin minimum diambil dari
aturan toko, lalu channel, lalu default (bawaan 0). HPP bundle = jumlah HPP
komponen × qty.

- Harga di bawah batas **tidak dikirim**. Kejadian dicatat sekali sebagai
  `channel_price_pushes` status `rejected` dan tampil di halaman Harga.
- SKU **tanpa HPP tidak dikirim** sama sekali (batas tidak bisa dihitung).
- SKU tanpa harga dasar dan tanpa override dilewati.
- Pesan penolakan tidak memuat angka HPP.

## Siapa melihat apa

| Izin | Fungsi |
| --- | --- |
| `prices.view` | Membuka halaman Harga, pratinjau, riwayat |
| `prices.update` | Ubah harga dasar, override, aturan |
| `prices.view_cost` | Melihat kolom HPP dan batas bawah |
| `channels.update` | Diperlukan juga untuk menyalakan kirim harga |

Role Admin mendapatkan semuanya; Staff Gudang tidak. Berikan
`prices.view_cost` hanya ke role yang boleh melihat HPP.

## Riwayat

Setiap perubahan harga dasar, override, aturan dan saklar kirim harga
dicatat di `channel_price_changes` (siapa, kapan, nilai lama → baru).
Riwayat kiriman ada di `channel_price_pushes` (dipangkas `model:prune`).

## Mengirim harga

- Hanya jalan bila `CHANNEL_SYNC_ENABLED=true` **dan** saklar
  "Kirim harga" toko menyala. Saklar bawaannya mati dan menyalakannya
  minta konfirmasi (Optima tidak boleh ikut mengubah harga toko yang sama).
- Perubahan harga mengantrekan `PushChannelPrices` 30 detik kemudian;
  `channels:dispatch` juga mengirim ulang tiap
  `CHANNEL_PRICE_PUSH_MINUTES` (bawaan 15).
- Hanya listing yang harganya berbeda dari `price_pushed` yang dikirim,
  dalam batch (50 per panggilan) dan lewat rem laju per toko yang sama
  dengan sinkron stok (anggaran `prices` = 2).
- Gagal per SKU dicatat di listing (`price_push_error`) dan dicoba lagi
  pada putaran berikutnya.

## Endpoint (belum diverifikasi)

Optima tidak punya kode harga, jadi endpoint diambil dari dokumentasi dan
**harus dicek di sandbox sebelum dinyalakan**:

- Shopee: `POST /api/v2/product/update_price`, body
  `{item_id, price_list: [{model_id, original_price}]}` (model_id 0 untuk
  item tanpa varian), kegagalan di `failure_list`.
- TikTok Shop: `POST /product/{versi}/products/{id}/prices/update`, body
  `{skus: [{id, price: {amount, currency}}]}`.

Semua tes memakai HTTP palsu; tidak ada panggilan ke API sungguhan.

## Setelah deploy

1. `php artisan migrate`
2. `php artisan db:seed --class=RolePermissionSeeder` (izin `prices.*`).
3. Isi HPP dan harga dasar, cek halaman Harga → pratinjau.
4. Uji endpoint di sandbox, baru nyalakan "Kirim harga" per toko.
