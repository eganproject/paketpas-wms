# Packing dari pesanan toko (tanpa Import Resi)

Pesanan Shopee/TikTok Shop yang ditarik dari toko terhubung, dan dokumen
Penjualan Manual, langsung dikerjakan di QC Kemas lalu Serah Terima Paket.
Import Resi tidak dipakai lagi (bisa dinyalakan kembali sebagai jalur darurat).

## Alur

```
channel_orders (Shopee/TikTok)          Penjualan Manual (outbounds, type regular)
        │ dibayar + resi terbit                 │
        │ + semua SKU terpetakan                │ scan nomor dokumen (OUT-...)
        ▼                                       │ di QC Kemas
shipment_orders (Pesanan)                       │
        │ scan resi di QC Kemas                 │
        ▼                                       ▼
outbounds draf (barang discan satu per satu, resi_verified_at terisi)
        │ semua barang discan
        ▼
Serah Terima Paket ── scan resi / nomor dokumen ──▶ outbound posted (stok berkurang)
```

- `ChannelOrderFulfillment::sync()` dipanggil tiap kali pesanan toko disimpan
  (webhook, polling, atur kirim). Pesanan naik menjadi `shipment_orders`
  bila: status `to_ship`, resi sudah ada, status marketplace bukan batal, dan
  semua barisnya terpetakan ke barang. Kolom `channel_orders.shipment_order_id`
  unik, jadi satu pesanan toko paling banyak punya satu pesanan gudang.
- Bila resi yang sama sudah ada dari Import Resi lama, pesanan toko
  disambungkan ke baris itu (tidak dibuat ganda). Bila resi itu sudah dipakai
  pesanan toko lain, pesanan tidak dinaikkan dan alasannya dicatat di
  `sync_error`.
- Pesanan yang menunggu (belum ada resi atau SKU belum dipetakan) dicoba lagi
  tiap polling dan setiap kali pemetaan SKU diubah (`retryWaiting`).
- Isi pesanan dan resi dari marketplace hanya disalin ulang selama gudang
  belum membuat dokumen. Setelah itu perubahan dicatat di `sync_error`
  supaya dicek orang, bukan diubah diam-diam.

## Cadangan stok: sekali per pesanan

Stok tersedia untuk toko = stok − dokumen gudang draf/menunggu − cadangan
pesanan toko. Setiap pesanan dihitung di tepat satu tahap:

| Tahap | Dihitung dari |
|---|---|
| Pesanan toko belum naik (`unpaid`, `to_ship`) | `channel_order_items` |
| Sudah naik, belum ada dokumen gudang | `shipment_order_items` |
| Dokumen draf/menunggu (sedang dikemas) | `Outbound::committedLines()` |
| Dokumen terkirim | stok sudah berkurang |
| Batal (marketplace atau tangan) | tidak dihitung |

Karena tahapnya saling meniadakan, webhook yang datang ulang dan polling yang
membaca pesanan yang sama tidak pernah menambah cadangan. Pesanan dari
klien lain tidak terlihat (semua kueri lewat `TenantDB` dan `BelongsToTenant`).

Pembatalan dari marketplace menandai pesanan gudang batal (`cancelled_by`
kosong = oleh marketplace) dan menarik dokumen yang masih menunggu
persetujuan kembali ke draf. Bila marketplace membatalkan pembatalan,
pesanan gudang aktif lagi, kecuali dibatalkan orang di Paketpas.

Setiap perubahan (pesanan masuk, dokumen dibuat/diubah/terkirim/dihapus)
mengantrekan kirim stok ke toko yang menjual barang itu, sehingga alokasi
stok per toko memakai angka terbaru.

**Kapan stok benar-benar berkurang:** saat Serah Terima (dokumen posted),
seperti sebelumnya. Sebelum itu stok hanya dicadangkan.

## Atur kirim & label (di balik saklar)

`CHANNEL_SHIPPING_ENABLED=true` (bersama `CHANNEL_SYNC_ENABLED=true`)
memunculkan tombol **Atur kirim** dan **Label** di Pesanan › Dari Toko.
Keduanya hanya jalan saat orang menekan tombol, tidak otomatis.

- Atur kirim memakai `ship_method` toko atau `CHANNEL_SHIP_METHOD`
  (`dropoff` bawaan; `pickup` memakai alamat & jadwal jemput pertama).
  Kurir non-integrasi ditolak dan diarahkan ke Seller Center.
- Resi yang terbit langsung menaikkan pesanan ke gudang.
- Label PDF disimpan sekali di `tenants/{tenant}/channel-labels/{id}.pdf`
  pada disk `CHANNEL_LABEL_DISK`.
- Endpoint Shopee (`get_shipping_parameter`, `ship_order`,
  `create_shipping_document`) dan TikTok (`packages/.../ship`,
  `shipping_documents`) ditulis dari dokumentasi dan **belum diuji di
  sandbox**. Biarkan saklar mati sampai diuji.

## Penjualan Manual

Tetap dibuat dari menu Penjualan Manual. Untuk dikemas, scan nomor
dokumennya (OUT-...) di QC Kemas: dokumen terbuka, barang discan, lalu masuk
antrean Serah Terima. Dokumen manual yang tidak lewat QC Kemas masih bisa
diproses langsung dari halaman dokumennya (perilaku lama).

## Import Resi

Disembunyikan bila `SHIPMENT_IMPORT_ENABLED=false` (bawaan): menu, tombol,
dan halaman unggah/riwayat dialihkan ke Pesanan. Tabel dan data lama tidak
dihapus: resi lama tetap tampil di Pesanan, detail batch tetap bisa dibuka
dari baris pesanannya, dan resi lama yang masih terbuka tetap bisa discan di
QC Kemas sampai selesai.

## Migrasi

`2026_12_16_000001_link_channel_orders_to_packing` membuat
`shipment_orders.shipment_import_id` boleh kosong, membuat
`channel_orders.shipment_order_id` unik, dan menambah kolom atur kirim/label.
Rollback ditolak selama masih ada pesanan gudang yang berasal dari toko
(tanpa batch import), supaya data tidak hilang.
