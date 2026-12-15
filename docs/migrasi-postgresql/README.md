# Pindah data live dari MySQL ke PostgreSQL

Panduan ini dipakai **sekali**, saat Paketpas berpindah dari MySQL ke
PostgreSQL. Urutannya sudah dicoba dari awal sampai akhir pada salinan
database dengan data contoh (teks beremoji, tanda kutip, JSON, boolean,
tanggal, angka desimal).

Prinsipnya: tabel di PostgreSQL dibuat oleh `php artisan migrate` (supaya
tipe kolomnya sama persis dengan yang diuji), lalu **hanya isinya** yang
disalin dari MySQL dengan [pgloader](https://pgloader.io).

## 0. Yang perlu ada lebih dulu

- Server PostgreSQL 14 ke atas (diuji di 16), dengan akun superuser untuk
  proses salin. Shared hosting Hostinger umumnya tidak menyediakan
  PostgreSQL, jadi ini VPS atau layanan PostgreSQL terkelola. Cara
  memasangnya di VPS ada di `VPS.md`.
- PHP di server aplikasi punya ekstensi `pdo_pgsql`.
- `pgloader` terpasang di mesin yang bisa menjangkau kedua database
  (`apt install pgloader` di Ubuntu/Debian).
- Waktu henti singkat. Untuk data sebesar sekarang, penyalinan butuh
  hitungan menit.

## 1. Gladi bersih (tanpa menyentuh live)

1. Ambil cadangan MySQL live:
   `mysqldump --single-transaction --routines --default-character-set=utf8mb4 NAMA_DB > paketpas-mysql-YYYYMMDD.sql`
2. Pulihkan cadangan itu ke MySQL lokal atau di VPS.
3. Buat database PostgreSQL kosong dengan urutan huruf yang wajar:
   ```sql
   CREATE DATABASE paketpas_gladi
     TEMPLATE template0 ENCODING 'UTF8'
     LOCALE_PROVIDER icu ICU_LOCALE 'und' LOCALE 'C.UTF-8';
   ```
   (Penjelasan pilihan urutan huruf ini ada di `VPS.md`.)
4. Arahkan `.env` ke database itu (`DB_CONNECTION=pgsql`), lalu
   `php artisan migrate --force`. **Jangan** jalankan seeder: isinya ikut
   tersalin dari MySQL.
5. Isi `paketpas.load` dengan alamat dan sandi, lalu `pgloader paketpas.load`.
   Kolom `errors` di ringkasan akhir harus 0 semua.
6. Bandingkan jumlah baris:
   `MYSQL="mysql -uUSER -pSANDI NAMA_DB" PSQL="psql -At -U postgres -d paketpas_gladi" ./cek-jumlah-baris.sh`
   Semua baris harus `ok`.
7. Jalankan aplikasi terhadap database gladi, masuk, lalu buka halaman
   utama: dasbor, pesanan, barang, stok, laporan pemilik, scan keluar.
   Cocokkan beberapa angka (total stok, jumlah pesanan terbuka) dengan
   aplikasi live.

## 2. Hari pindah

1. Pasang mode perawatan di live: `php artisan down`.
2. Ambil cadangan MySQL terakhir (perintah di langkah 1.1) dan simpan di
   dua tempat. Ini titik kembali.
3. Ulangi langkah 1.3 sampai 1.6 untuk database `paketpas` yang sungguhan.
4. Deploy kode dari branch PostgreSQL, ubah `.env` di server:
   `DB_CONNECTION=pgsql`, `DB_HOST`, `DB_PORT=5432`, `DB_DATABASE`,
   `DB_USERNAME`, `DB_PASSWORD`, `DB_SSLMODE`.
5. `php artisan config:cache && php artisan route:cache && php artisan view:cache`
6. `php artisan up`, lalu periksa halaman yang sama seperti langkah 1.7
   dan coba satu scan resi dan satu login dari aplikasi HP.
7. Biarkan database MySQL lama tetap ada (hanya baca) setidaknya dua
   minggu.

## 3. Kalau harus kembali ke MySQL

Selama belum ada transaksi baru yang penting di PostgreSQL:

1. `php artisan down`
2. Deploy ulang kode versi sebelumnya (commit sebelum branch ini digabung).
3. Kembalikan `.env` ke `DB_CONNECTION=mysql` dengan isian lama, lalu
   `php artisan config:cache`.
4. `php artisan up`.

Database MySQL lama tidak berubah selama pindah, jadi tidak ada yang perlu
dipulihkan. Bila PostgreSQL sudah dipakai beberapa jam, transaksi di
rentang itu harus dicatat ulang di MySQL secara manual; karena itu
putuskan kembali atau lanjut dalam jam pertama.

## Beda perilaku yang perlu diingat

- PostgreSQL membedakan huruf besar-kecil saat mencocokkan teks dengan
  `=`. Pencarian di aplikasi sudah memakai `whereLike` (tanpa peduli
  huruf), login sudah menyeragamkan email ke huruf kecil, dan SKU sudah
  disimpan huruf besar.
- Indeks unik juga membedakan huruf: `ABC-1` dan `abc-1` bisa sama-sama
  tersimpan. Di MySQL keduanya bentrok.
- Kolom kosong (NULL) diurutkan paling akhir pada urutan naik, kebalikan
  MySQL. Bila ada daftar yang urutannya terasa berubah, ini penyebabnya.
