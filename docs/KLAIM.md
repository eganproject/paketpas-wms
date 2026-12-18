# Klaim Retur & Barang Hilang

Modul berbayar `marketplace_claims` (`ModuleAccess::CLAIMS`), menu **Retur › Klaim** (`/app/claims`).
Izin: `claims.view`, `claims.create` (buat/ubah klaim, unggah & hapus bukti), `claims.resolve` (catat diajukan,
disetujui, ditolak, dana diterima). Admin mendapat ketiganya, Staf Gudang `view` + `create` (lewat migrasi
`2027_01_08_000020`, tanpa seeder). Nilai rupiah klaim ikut grup data sensitif **Harga jual** (`fields.selling_price`):
pengguna tanpa izin itu tetap bisa membuat klaim dan mengunggah bukti, tetapi tidak melihat/mengubah nilainya
(nilai diambil dari pesanan).

## Perlu Diklaim (deteksi otomatis, `App\Claims\ClaimCandidates`)

Dihitung saat halaman dibuka, tanpa memanggil marketplace. Kejadian yang sudah punya klaim tidak muncul lagi.

| Kejadian | Aturan |
|---|---|
| Retur belum kembali | `channel_returns` yang barangnya harus kembali, dokumen retur gudangnya belum diposting, lebih dari `claims.return_overdue_days` (bawaan 14) hari sejak pengajuan retur |
| Paket tertahan di kurir | pesanan masih `shipped` lebih dari `claims.transit_overdue_days` (bawaan 7) hari sejak dikirim (`shipment_orders.shipped_at`, cadangan `external_updated_at`) |
| Retur kembali rusak / tidak sesuai | dokumen retur marketplace terposting 60 hari terakhir dengan barang rusak atau barang bukan milik kita |

"Buat klaim" mengisi otomatis toko, pesanan, resi, kurir, barang + harga jual dari pesanan, nilai (dana refund retur
atau total pesanan), tanggal kejadian, dan batas pengajuan (`claims.deadline_days`, bawaan 7 hari). Klaim manual
bisa dibuat dari nomor pesanan/resi.

## Alur status

`draft` (siapkan bukti) → `submitted` (diajukan, no. tiket) → `approved` (nilai disetujui) / `rejected` (wajib alasan)
→ `paid` (dana diterima + tanggal). `cancelled` wajib alasan. Ditolak bisa diajukan banding; dana diterima bisa dibuka
lagi bila salah catat. Setiap perpindahan tercatat di `marketplace_claim_events`.

## Bukti

`marketplace_claim_attachments` di disk privat `local` (`tenants/<id>/claims/Y/m`), hanya dibuka lewat route berizin.
Foto (JPG/PNG/WEBP/HEIC), video (MP4/MOV/WEBM, untuk video kemas/unboxing), PDF; maks. 50 MB per file, 10 per unggahan.
Server perlu `client_max_body_size`/`upload_max_filesize` cukup besar (lihat DEPLOY.md).

## Keterkaitan

- **Rekonsiliasi Dana**: detail klaim menampilkan dana seharusnya/dana cair/keadaan pesanan; daftar Rekonsiliasi
  menampilkan tautan klaim per pesanan dan kini bisa dicari per no. pesanan/resi.
- **Akuntansi** (`App\Claims\ClaimJournal`): saat dana diterima, D Piutang Marketplace (klaim ke marketplace) atau
  Kas & Bank (klaim ke kurir), K Pendapatan Klaim & Ganti Rugi (4-9200, akun bawaan baru). Status lain menghapus jurnal.
  Barang yang hilang sudah keluar persediaan saat pesanan dikirim, jadi klaim tidak menyentuh persediaan.
- Menutup modul tidak menghapus data klaim maupun file bukti.
