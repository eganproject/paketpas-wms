# Tampilan admin Paketpas (Next.js)

Tampilan admin Paketpas di alamat `/app` (satu-satunya tampilan admin). Halaman dibangun sebagai berkas
statis (`output: "export"`) dan dilayani Laravel; datanya diambil dari
controller admin (`/admin/...`), yang
menjawab JSON bila permintaan membawa header `X-Paketpas-Client: next`.

## Perintah

```bash
npm ci
npm run dev        # http://localhost:3000/app, data dari PAKETPAS_BACKEND (bawaan http://127.0.0.1:8000)
npm run lint
npm run typecheck
npm test           # vitest
npm run build      # next build + salin ke ../storage/frontend dan ../public/frontend-assets
```

Untuk `npm run dev`, jalankan juga Laravel (`php artisan serve`) dan
masuk sekali lewat `http://127.0.0.1:8000/login`.

## Susunan

- `src/app/<bagian>/` — satu folder per halaman admin. Alamat dengan id
  memakai `detail?id=` (`/admin/inbounds/5/edit` → `/app/inbounds/detail/edit?id=5`).
- `src/components/ui/` — komponen gaya nomor 5 (tabel, panel kanan, filter, kartu angka, grafik kecil).
- `src/components/shell/` — sidebar, menu pengguna, palet perintah.
- `src/components/<bagian>/` — bagian khusus satu halaman.
- `src/hooks/` — `useAdminPage` (ambil data), `useAdminAction` (kirim form/tombol), `useQueryState` (filter di alamat).
- `src/lib/` — klien HTTP, pemetaan alamat, format angka/tanggal (Asia/Jakarta).

Aturan lengkap memindahkan atau mengubah halaman, termasuk daftar periksa
audit, ada di [PORTING.md](./PORTING.md). Langkah deploy ada di
`DEPLOY.md` bagian 17.
