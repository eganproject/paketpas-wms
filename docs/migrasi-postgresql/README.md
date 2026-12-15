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
  memasangnya di VPS ada di `VPS.md`, dan aplikasinya di
  `APLIKASI-VPS.md`.
- PHP di server aplikasi punya ekstensi `pdo_pgsql`.
- `pgloader` dan MariaDB sementara di VPS
  (`sudo apt install -y pgloader mariadb-server`). Cadangan MySQL dari
  hosting dipulihkan ke MariaDB itu, lalu pgloader menyalin dari sana.
  Dengan begitu MySQL di hosting tidak perlu dibuka untuk akses dari luar.
  Setelah pindah selesai dan dua minggu berlalu, MariaDB ini boleh dihapus.
- Waktu henti singkat. Untuk data sebesar sekarang, penyalinan butuh
  hitungan menit.

## 1. Gladi bersih (tanpa menyentuh live)

1. Ambil cadangan MySQL live. Lewat SSH hosting:
   `mysqldump --single-transaction --routines --default-character-set=utf8mb4 NAMA_DB > paketpas-mysql-YYYYMMDD.sql`
   Tanpa SSH: hPanel → Databases → phpMyAdmin → Export, format SQL.
2. Salin berkas itu ke VPS dan pulihkan ke MariaDB sementara:
   ```bash
   sudo mysql -e "CREATE DATABASE paketpas_lama CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
     CREATE USER 'salin'@'127.0.0.1' IDENTIFIED BY 'SANDI_SEMENTARA';
     GRANT SELECT ON paketpas_lama.* TO 'salin'@'127.0.0.1';"
   sudo mysql --default-character-set=utf8mb4 paketpas_lama < paketpas-mysql-YYYYMMDD.sql
   ```
   Di `paketpas.load`, `FROM` menjadi
   `mysql://salin:SANDI_SEMENTARA@127.0.0.1:3306/paketpas_lama`, dan
   `ALTER SCHEMA 'paketpas_lama' RENAME TO 'public'`.
3. Buat database PostgreSQL kosong dengan urutan huruf yang wajar:
   ```sql
   CREATE DATABASE paketpas_gladi
     TEMPLATE template0 ENCODING 'UTF8'
     LOCALE_PROVIDER icu ICU_LOCALE 'und' LOCALE 'C.UTF-8';
   ```
   (Penjelasan pilihan urutan huruf ini ada di `VPS.md`.)
4. Arahkan `.env` ke database itu (`DB_CONNECTION=pgsql`). Skema harus
   sama persis dengan MySQL live, jadi jalankan migrasi dari versi sebelum
   multi-tenant: `git checkout 406c358`, lalu `php artisan migrate --force`.
   **Jangan** jalankan seeder: isinya ikut tersalin dari MySQL. Kalau
   migrasi dijalankan dari versi terbaru, kolom `tenant_id` sudah ada dan
   wajib diisi, sehingga penyalinan pgloader gagal.
   Setelah langkah 5 dan 6 selesai: `git checkout main`, lalu
   `php artisan migrate --force` untuk menambah tenant, channel, harga, dan
   langganan (data lama otomatis menjadi tenant 1).
5. Isi `paketpas.load` dengan alamat dan sandi, lalu `pgloader paketpas.load`.
   Kolom `errors` di ringkasan akhir harus 0 semua.
6. Bandingkan jumlah baris:
   `MYSQL="mysql -uUSER -pSANDI NAMA_DB" PSQL="psql -At -U postgres -d paketpas_gladi" ./cek-jumlah-baris.sh`
   Semua baris harus `ok`.
7. Jalankan aplikasi terhadap database gladi, masuk, lalu buka halaman
   utama: dasbor, pesanan, barang, stok, laporan pemilik, scan keluar.
   Cocokkan beberapa angka (total stok, jumlah pesanan terbuka) dengan
   aplikasi live.

## 2. Sehari sebelum pindah

- Turunkan TTL catatan DNS domain ke 300 detik (5 menit) di pengelola
  domain, supaya perpindahan ke VPS cepat tersebar dan cepat dibatalkan.
- Pastikan VPS sudah siap sampai langkah 6 di `APLIKASI-VPS.md`, dan gladi
  di langkah 1 berhasil.

## 3. Hari pindah

1. Pasang mode perawatan di hosting: `php artisan down`. Mulai dari sini
   tidak ada data baru yang masuk.
2. Ambil cadangan MySQL terakhir (perintah di langkah 1.1) dan simpan di
   dua tempat. Ini titik kembali.
3. Di VPS, pulihkan cadangan terakhir itu ke MariaDB sementara
   (`DROP DATABASE paketpas_lama` lalu langkah 1.2 lagi). Kosongkan
   database `paketpas` dan isi ulang dari versi sebelum multi-tenant:
   `git checkout 406c358`, `php artisan migrate:fresh --force`, lalu
   `pgloader paketpas.load` dan `cek-jumlah-baris.sh`. Semua harus `ok`.
   Setelah itu `git checkout main` dan `php artisan migrate --force`.
4. Salin folder `storage/app` dari hosting ke VPS (`APLIKASI-VPS.md`,
   bagian "Berkas unggahan").
5. Ubah catatan DNS domain ke IP VPS.
6. Setelah domain mengarah ke VPS (cek dengan `nslookup domain-anda.com`),
   jalankan certbot dan cache (`APLIKASI-VPS.md`, langkah 7).
7. Periksa halaman yang sama seperti langkah 1.7, coba satu scan resi,
   satu login dari aplikasi HP, dan satu absen.
8. Biarkan aplikasi di hosting tetap dalam mode perawatan dan database
   MySQL lama tetap ada setidaknya dua minggu.

## 4. Kalau harus kembali ke hosting

Selama belum ada transaksi baru yang penting di VPS:

1. Kembalikan catatan DNS ke IP hosting.
2. Di hosting: `php artisan up`. Kode dan `.env` di hosting tidak pernah
   diubah, jadi aplikasi lama langsung jalan dengan MySQL seperti semula.
3. Di VPS: `php artisan down`.

`pgloader` hanya membaca MySQL, jadi tidak ada yang perlu dipulihkan di
sana. Bila VPS sudah dipakai beberapa jam, transaksi di rentang itu harus
dicatat ulang di aplikasi lama; karena itu putuskan kembali atau lanjut
dalam jam pertama.

## Beda perilaku yang perlu diingat

- PostgreSQL membedakan huruf besar-kecil saat mencocokkan teks dengan
  `=`. Pencarian di aplikasi sudah memakai `whereLike` (tanpa peduli
  huruf), login sudah menyeragamkan email ke huruf kecil, dan SKU sudah
  disimpan huruf besar.
- Indeks unik juga membedakan huruf: `ABC-1` dan `abc-1` bisa sama-sama
  tersimpan. Di MySQL keduanya bentrok.
- Kolom kosong (NULL) diurutkan paling akhir pada urutan naik, kebalikan
  MySQL. Bila ada daftar yang urutannya terasa berubah, ini penyebabnya.
