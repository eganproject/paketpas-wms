# Lapisan channel bersama (tahap 2)

Satu bentuk data untuk semua marketplace. Driver Shopee dan TikTok Shop
(tahap 3) hanya menerjemahkan API masing-masing ke bentuk ini; menyimpan,
mencocokkan SKU, menghitung stok, membatasi laju, dan mencatat riwayat
dikerjakan di sini, sama untuk semua channel.

## Tabel (semua milik tenant, kolom `tenant_id`)

| Tabel | Isi |
| --- | --- |
| `channel_accounts` | Toko marketplace klien. Token toko di `credentials` (terenkripsi APP_KEY). `(channel, environment, external_shop_id)` unik global: satu toko hanya milik satu klien, supaya webhook tanpa sesi bisa diarahkan ke tepat satu tenant. |
| `channel_listings` | Produk/varian marketplace ↔ `products.id` (barang biasa atau paket). `match_type` auto/manual; pasangan manual tidak pernah ditimpa. Juga hasil kirim stok terakhir (`stock_pushed`). |
| `channel_orders`, `channel_order_items` | Pesanan dalam status seragam: `unpaid, to_ship, shipped, delivered, completed, cancelled, returned`. `shipment_order_id` diisi tahap 3 saat dokumen gudang dibuat. |
| `channel_stock_syncs` | Catatan kirim/baca stok per listing. |
| `channel_sync_runs` | Riwayat tiap jalan sinkron (operasi, pemicu, status, durasi, galat yang sudah disensor). |
| `channel_webhook_events` | Push marketplace, disimpan dulu lalu diproses di antrean. SHA-256 isi = anti-dobel. |

Kunci asing antar-tabel klien (mis. `product_id`, `channel_account_id`)
diperiksa pemiliknya setiap simpan (`ChecksTenantReferences`): baris
tenant A tidak bisa menunjuk barang atau toko tenant B.

## Kontrak driver

`App\Channels\Contracts\ChannelDriver`: `fetchOrders`, `fetchOrder`,
`fetchListings`, `pushStock` (batch), `refreshCredentials`,
`verifyWebhook`, `parseWebhook`, `rateLimits`, `maxStockBatch`.
Contoh lengkap: `App\Channels\Drivers\FakeChannelDriver` (dipakai tes).

Driver didaftarkan di `config/channels.php` (`drivers`). Selama kosong,
tidak ada toko yang bisa disinkron dan webhook dijawab 404.

Galat dari driver harus memakai kelas ini:

| Kelas | Akibat |
| --- | --- |
| `ChannelRateLimited` | Toko diistirahatkan (`throttled_until`), jeda berlipat 1, 2, 4, 8 menit… maks 1 jam, plus acak ≤10%. |
| `ChannelAuthExpired` | Toko jadi `expired`, berhenti sampai dihubungkan ulang. |
| `ChannelPermanentError` | Dicatat, tidak diulang. |
| `ChannelException` | Dianggap sementara: jeda berlipat, diulang nanti. |

## Webhook dulu, polling jarang

Optima menarik pesanan tiap 5 menit, mengirim stok yang berbeda tiap menit
**dan semua SKU tiap 30 menit**; Shopee lalu menandai "abnormal API
behavior" (14 Des 2026, penyebab belum dipastikan). Di sini:

- Webhook (`POST /api/webhooks/channels/{channel}`) → tanda tangan
  diperiksa → toko dicari → disimpan → satu `fetchOrder` untuk pesanan itu.
- Polling pesanan hanya jaring pengaman: tiap 30 menit bila webhook toko
  hidup (ada push 30 menit terakhir), 10 menit bila tidak.
- Stok dikirim hanya untuk listing yang angkanya berubah (debounce 30 dtk
  setelah stok barang berubah). Kirim ulang semua paling sering sekali
  sehari. Kirim stok **mati** per toko sampai klien menyalakan.
- Anggaran panggilan per toko per menit per jenis pekerjaan dari
  `RateLimitPolicy` driver, sengaja jauh di bawah batas resmi.

Semua angka di `config/channels.php`.

## Antrean

Setiap pekerjaan memakai `App\Jobs\Concerns\TenantAwareJob`: wajib membawa
`tenant_id`, ditolak bila tidak ada, dibuang bila tenantnya nonaktif, dan
tidak bisa diantrekan untuk tenant lain dari dalam tenant yang aktif.
Pekerjaan membawa id, bukan model (model akan dimuat ulang sebelum tenant
terpasang dan hasilnya kosong). Tes `ChannelJobTenancyTest` memeriksa
semua kelas di `app/Jobs`.

`php artisan channels:dispatch` mengantrekan pekerjaan yang sudah waktunya
untuk semua toko. **Belum dijadwalkan**: dinyalakan bersama driver tahap 3
(`Schedule::command('channels:dispatch')->everyMinute()->withoutOverlapping()`),
begitu juga `model:prune` untuk `ChannelSyncRun`, `ChannelStockSync`,
`ChannelWebhookEvent` (30 hari).

## Stok yang dikirim

```
barang biasa = stok rak − unit di dokumen keluar belum diproses
             − unit pesanan marketplace unpaid/to_ship tanpa dokumen gudang
paket        = paket utuh dari sisa komponennya
hasil        = max(0, angka di atas − settings.stock_buffer toko)
```

Barang/paket nonaktif = 0.

## Rahasia

- Token toko hanya lewat `ChannelAccount::storeCredentials()`; tidak bisa
  diisi massal, tidak ikut `toArray()`/JSON/dump, terenkripsi di basis data.
- Kunci aplikasi marketplace (partner key, app secret) milik platform,
  disimpan di `.env` (tahap 3), bukan per klien.
- Setiap galat yang disimpan lewat `SecretRedactor`.
- Driver tidak boleh menyimpan data pembeli/rahasia di `payload` webhook.
- Mengganti APP_KEY membuat token toko tidak terbaca: semua toko harus
  dihubungkan ulang.

## Ruang untuk tahap 4 (harga per channel)

`channel_listings.channel_price` hanya harga yang terbaca dari marketplace.
Aturan harga per channel/toko akan jadi tabel sendiri (mis.
`channel_price_rules`) yang menunjuk `channel_account_id` + `product_id`,
plus `pushPrice()` di kontrak driver. Tidak ada yang menghalanginya di sini.
