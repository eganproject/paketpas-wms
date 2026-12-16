# Membuat dan mengubah halaman admin (Next.js)

Halaman Blade admin sudah dihapus; Next.js satu-satunya tampilan admin.
Controller tetap memanggil `view('admin.x', [...])`: `App\View\PageViewFinder`
menjawab nama view `admin.*`/`profile.*` yang tidak ada dengan
`resources/views/app-redirect.blade.php` (peramban dialihkan ke `/app/...`),
sedangkan permintaan Next mendapat datanya sebagai JSON. Nama view tetap
dikirim sebagai `view` di jawaban JSON.

Panduan ini dipakai untuk setiap halaman admin. Contoh lengkap
yang sudah jadi: **Barang** (`src/app/products/page.tsx`,
`src/components/products/product-detail.tsx`, `src/app/products/detail/page.tsx`,
tesnya di `src/app/products/__tests__/`).

## Cara kerjanya

- Halaman Next.js tidak punya API sendiri. Setiap halaman memanggil **controller
  admin** (`GET /admin/...`) dengan header
  `X-Paketpas-Client: next`. Middleware `NextFrontendResponses` lalu mengubah
  jawaban:
  - `view(...)` → `200 {view, data, flash}`; `data` = variabel view, diserialisasi `App\Support\Frontend\ViewDataSerializer`.
  - `redirect()` → `200 {redirect, flash}`; validasi gagal → `422 {message, errors, flash}`.
  - Tenant hanya baca → `423 {message, read_only: true}`; izin kurang → `403`; belum login → `401`.
- Karena controller tidak berubah, **izin, tenant, validasi, dan aturan bisnis
  tetap di Laravel**. Jangan menulis ulang aturan di React; React hanya
  menampilkan dan mengirim form.
- Build statis (`output: "export"`, basePath `/app`). Alamat:
  `/admin/x` → `/app/x`; `/admin/x/{id}` → `/app/x/detail?id=…`;
  `/admin/x/{id}/edit` → `/app/x/detail/edit?id=…`. Lihat `src/lib/routes.ts`.
  Jadi halaman detail = `src/app/x/detail/page.tsx`, edit =
  `src/app/x/detail/edit/page.tsx`, dll. Semua admin GET punya paling banyak
  satu parameter.
- `useAdminPage` mengikuti jawaban `{redirect}` pada GET (mis. stasiun scan
  ditutup); `useAdminAction` mengikuti redirect ke `/admin/...` maupun
  `redirect()->back()` yang menunjuk halaman `/app` yang sedang dibuka.
- Unduhan (export, pdf, template, download, attachment, selfie, photo,
  surat-jalan, excel, failures) tetap dibuka langsung: `<a href={buildUrl("/admin/x/export", query)} download>`.
  Tidak perlu halaman Next.

## Serializer: data apa yang sampai ke React

- Model → `attributesToArray()` + relasi yang **sudah dimuat** (snake_case) +
  `frontendAttributes()` bila model punya method itu.
- Tanggal dikirim dalam zona Asia/Jakarta: kolom cast `date` → `"2026-12-16"`,
  kolom waktu → `"2026-12-16T06:30:00+07:00"` (bukan UTC seperti `toArray()`
  bawaan). Untuk `DateInput` pakai `dateInputValue()` dari `@/lib/format`.
- Data sensitif (HPP, laba, harga jual, gaji, …) hanya terkirim ke pemegang
  izin `fields.<grup>` (`fields.cost`, `fields.profit`, `fields.selling_price`, …).
  Daftar kuncinya ada di `app/Modules/Definitions/*` (`sensitiveFields()`),
  lihat `docs/MODULE-SETTINGS.md`. `min_margin_percent` juga terlihat di halaman
  harga untuk `prices.update`. Cek di React dengan `can("fields.cost")`.
- Kunci yang berakhiran `_token`, `_secret`, `_password` selalu dibuang,
  juga untuk nilai boolean; pakai nama lain (mis. `stock_api_token_exists`).
- Nilai turunan dari method model (`$product->isBundle()`,
  `$movement->sourceLabel()`) dikirim lewat `frontendAttributes(): array`
  di model, contoh di `app/Models/Product.php` dan `StockMovement.php`.
  **Wajib:** tidak boleh memicu kueri tambahan. Tes memakai
  `Model::preventLazyLoading()`; pakai `relationLoaded()` dan kembalikan `null`
  bila relasi tidak dimuat.
- Kolom rahasia (password, token, secret, api_key, …) selalu dibuang. Kolom
  data sensitif dibuang untuk pengguna tanpa izin `fields.<grup>`. Jadi di React
  selalu anggap kolom itu **bisa tidak ada**.
- Paginator → `{data: [...], meta: {current_page, last_page, per_page, total, from, to}}`.
- Array kosong PHP terkirim sebagai `[]` walaupun maksudnya objek
  (`committed: []`). Baca dengan `obj[key] ?? 0`, jangan `Object.keys` tanpa cek.
- Tanggal → string ISO 8601. Format dengan `src/lib/format.ts` (zona Asia/Jakarta).
- Data tambahan untuk halaman cukup ditambahkan langsung di controller;
  cabang `NextFrontendResponses::wantsNext($request)` tidak diperlukan lagi.
- Data berisi rahasia yang dimasking (mis. Kunci Marketplace) dikirim sebagai
  daftar `{key, masked, ...}`, karena kunci array berakhiran `_secret` dibuang.
- Cek bentuk data sebenarnya:
  `curl -s -b /tmp/cj -H "X-Paketpas-Client: next" http://127.0.0.1:8000/admin/...`
  (server dev dan cookie login admin sudah ada; data contoh sedikit).

## Struktur halaman (gaya nomor 5)

Gunakan komponen yang ada; jangan membuat gaya baru.

- `PageHeader` (judul + satu baris ringkasan + tombol aksi kanan).
- `StatGrid`/`StatCard` untuk angka ringkasan.
- `Card` berisi: `FilterChips` (pilihan cepat), `Toolbar` + `SearchInput` +
  `Select`, lalu `DataTable`, lalu `Pagination`.
- `DataTable`: kolom `primary` jadi judul kartu di HP, `hideOnMobile` untuk
  kolom sekunder, `sortKey` untuk urut (`?sort=&dir=` ke Laravel),
  `selectable` untuk aksi massal, `onRowClick` + `activeKey` untuk panel.
- Klik baris membuka **`Sheet`** (panel kanan; layar penuh di HP) berisi
  detail, dengan tombol perbesar ke halaman detail penuh. Baris yang dibuka
  disimpan di `?buka=<id>` (`useQueryState().open`). Isi detail dibuat sebagai
  satu komponen yang dipakai di sheet dan di halaman detail (lihat
  `ProductDetail`).
- Grafik: `Sparkline`, `StockBar`, `MeterRow`, `AreaTrend`, `Bars`
  (`src/components/ui/charts.tsx`).
- Lain-lain: `Badge` + `toneForStatus`, `Tabs`, `Modal`, `useConfirm()`
  (ganti `confirm-delete`), `DropdownMenu`, `EmptyState`, `ErrorState`,
  `Alert`, `Skeleton`, `DescriptionList`, `Field` + `Input`/`Select`/`Textarea`/`Checkbox`.
- Ikon hanya dari `@/components/icons` (`Icons.x`). Lucide v1 mengganti
  beberapa nama; tambahkan ikon baru hanya lewat koordinator.
- Izin: `useSession().can("x.y")` dan `<Can ability="x.y">`, sama dengan `@can`.
- Komponen khusus satu area taruh di `src/components/<area>/`. Komponen domain
  bersama: `src/components/domain/` (mis. `ProductThumb`, `Sku`, `StockStatusBadge`).

## Data dan aksi

- Baca: `useAdminPage<T>("/admin/x", query)` → `{data, isLoading, error, refetch}`.
  `T` = bentuk variabel view. Tulis interface TypeScript untuk `T`.
- Filter disimpan di alamat: `const { query, get, update, id, open } = useQueryState();`
  `update({search})` mengganti alamat dan halaman kembali ke 1.
- Kirim: `const action = useAdminAction();`
  `action.mutate({ method: "POST", path: "/admin/x", body })`. Setelah sukses:
  flash ditampilkan, data dimuat ulang, dan redirect Laravel diikuti
  (`/admin/x/5` → `/app/x/detail?id=5`). `followRedirect: false` bila tetap di halaman.
- Form: `useForm(initial)`; pada `onError`, `form.setErrors(error.errors)` bila
  `error.isValidation`. Galat array `items.0.qty` bisa dibaca `form.error("items")`.
  Nama field **harus sama** dengan yang divalidasi controller (cek FormRequest/validate).
  Unggah berkas: kirim `toFormData(values)` (PUT/PATCH otomatis jadi POST + `_method`).
- Tautan antarhalaman: `<Link href={linkHref("/admin/x/5")}>` (next/link
  menambah `/app`). Untuk alamat yang datang dari Laravel, selalu lewat `linkHref`.
- Halaman yang dulu Alpine + `resources/js/*.js` (scan, kalkulasi baris):
  baca JS-nya dan pindahkan perilakunya ke React. Pemindai barcode bekerja
  seperti keyboard (ketik cepat + Enter): input fokus otomatis, kembalikan
  fokus setelah tiap scan, bunyi/umpan balik.

## Responsif dan aksesibilitas

- Wajib nyaman di HP 360 px: tidak ada gulir samping kecuali di tabel lebar,
  tombol utama tetap terlihat, sheet jadi layar penuh, form satu kolom.
- Setiap kontrol punya label (`Field` atau `aria-label`); tombol ikon punya
  `aria-label`; warna bukan satu-satunya penanda status (badge berteks).
- Teks dalam Bahasa Indonesia. Tanpa tanda pisah panjang.

## Tes (wajib untuk setiap halaman)

1. **Laravel** `tests/Feature/Frontend/<Area>PagesTest.php`: untuk setiap
   halaman, buat data minimal, panggil rute dengan header
   `X-Paketpas-Client: next`, pastikan 200 JSON, `view` benar, dan kunci yang
   dibaca React ada (`assertJsonStructure`). Tambah tes izin (403 tanpa izin)
   dan tenant (data tenant lain tidak muncul) bila halaman punya data sendiri.
   Ikuti pola `tests/Feature/Frontend/FrontendAdapterTest.php`.
2. **Vitest** `src/app/<area>/__tests__/*.test.tsx`: render halaman dengan
   `mockApi` + `renderPage` (`src/test/render.tsx`), pastikan isi tampil,
   filter terkirim, aksi utama mengirim method/path/body yang benar, dan izin
   menyembunyikan tombol. Contoh: `src/app/products/__tests__/products-page.test.tsx`.

Perintah (jalankan dari folder masing-masing):

```bash
cd frontend && npx tsc --noEmit && npx eslint src/app/<area> src/components/<area> && npx vitest run src/app/<area>
cd .. && php artisan test tests/Feature/Frontend/<Area>PagesTest.php
```

Jangan menjalankan `next build` / `npm run build` (folder `.next` dipakai
bersama). Jangan menambah paket npm/composer.

## Audit setiap halaman sebelum dianggap selesai

Periksa sebelum selesai:
- [ ] Semua data, kolom, angka ringkasan, filter, urutan, paginasi ada.
- [ ] Semua tombol/aksi ada dengan izin yang sama seperti di controller, termasuk hapus, setujui, posting, batal.
- [ ] Pesan kosong, galat validasi per field, dan pesan flash tampil.
- [ ] Tidak ada kolom biaya/laba yang dipakai tanpa cek ada/tidaknya.
- [ ] Tampilan HP (kartu) dan desktop (tabel) sama-sama lengkap.
- [ ] Tes Laravel dan vitest lulus; tsc dan eslint bersih untuk berkas sendiri.

## Komponen form

Semua dari `@/components/ui/input`:

- `DateInput`, `MonthInput`, `DateTimeInput` — pemilih tanggal berbahasa
  Indonesia (Senin di kiri, tombol Hari ini/Kosongkan). Nilai sama dengan
  input bawaan (`2026-12-16`, `2026-12`, `2026-12-16T08:00`) dan `onChange`
  menerima `{target: {value}}`, jadi bisa langsung menggantikan
  `<Input type="date">`. Jangan memakai `type="date|month|datetime-local"` lagi.
- `DateRangePicker` — rentang tanggal dengan pilihan cepat
  (`standardPresets()`); saringan tanggal di daftar memakai ini lewat
  `RangeField`/`DateRangeFilter`.
- `Select` — daftar pilihan Radix dengan API lama (`value`, `onChange`,
  `options` atau `<option>`, `placeholder`, `name`). Nilai kosong (`""`)
  didukung.
- Tes: pilih opsi dengan `chooseOption(user, trigger, "Label")` dari
  `@/test/render`.
