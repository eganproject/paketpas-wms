# Rekonsiliasi Dana Marketplace

Modul berbayar `settlement_recon` (`ModuleAccess::SETTLEMENTS`), menu **Laporan Penjualan › Rekonsiliasi Dana**
(`/app/channels/settlements`). Izin `settlements.view` (+ `fields.selling_price`) dan `settlements.update` (tandai diperiksa,
tarik dana sekarang).

## Data

- `channel_payouts`: baris pencairan per pesanan dari marketplace (Shopee `payment/get_escrow_list`, TikTok Shop
  `finance/202309/statements` + `statement_transactions`). Ditarik oleh `PullChannelPayouts` lewat `channels:dispatch` tiap
  `channels.payouts.pull_hours` jam (bawaan 6) untuk toko yang sinkron pesanannya aktif; jendela pertama
  `lookback_days` (60 hari). Kursor di pengaturan toko `payouts_synced_until`.
- Jumlah per pesanan digulung ke `channel_orders.payout_amount` / `payout_released_at`. Pencairan yang pesanannya belum tertarik
  disimpan tanpa `channel_order_id` dan dicocokkan saat pesanan masuk.
- "Dana seharusnya" = `channel_orders.settlement_amount` (rincian dana pesanan yang sudah ditarik sebelumnya).

## Keadaan per pesanan (`SettlementReconciler`)

| Keadaan | Arti |
|---|---|
| Terlambat cair | pesanan selesai > `late_days` (14) hari dan belum ada dana cair |
| Ada selisih | dana cair ≠ dana seharusnya lebih dari `tolerance` (Rp 1) |
| Cair di pesanan batal/retur | ada pencairan pada pesanan batal/retur |
| Menunggu cair | selesai, belum cair, belum terlambat |
| Cocok | dana cair = dana seharusnya |
| Sudah diperiksa | ditandai manual (dengan catatan) |

Halaman: kartu ringkasan (sudah cair, belum cair, terlambat, total selisih), ringkasan per toko, daftar pesanan dengan saringan
keadaan/toko/tanggal, unduh Excel (`/admin/channels/settlements/export`), dan tombol **Tarik dana sekarang**.
