# Memasang aplikasi Paketpas di VPS

Aplikasi dan PostgreSQL di VPS yang sama. Pasang PostgreSQL lebih dulu
(`VPS.md`). Panduan ini untuk Ubuntu 24.04 dengan Nginx dan PHP 8.3, dan
sudah dicoba di Ubuntu 24.04: halaman login, masuk, dan dasbor terbuka,
`.env` tertolak dari luar.

Selama langkah 1–6, aplikasi lama di hosting tetap melayani pengguna.
Domain baru diarahkan ke VPS pada hari pindah (`README.md`).

## 1. Paket sistem

```bash
sudo apt update
sudo apt install -y nginx git unzip \
  php8.3-fpm php8.3-cli php8.3-pgsql php8.3-mbstring php8.3-xml \
  php8.3-zip php8.3-gd php8.3-curl php8.3-intl php8.3-bcmath
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer
```

`gd` dipakai untuk QR dan gambar di packing list, `zip` untuk impor dan
ekspor Excel.

Firewall: hanya SSH, HTTP, dan HTTPS. Port PostgreSQL tidak dibuka.

```bash
sudo ufw allow OpenSSH
sudo ufw allow 'Nginx Full'
sudo ufw enable
```

## 2. Kode

```bash
sudo mkdir -p /var/www/paketpas && sudo chown $USER: /var/www/paketpas
git clone https://github.com/eganproject/paketpas-wms.git /var/www/paketpas
cd /var/www/paketpas
composer install --no-dev --optimize-autoloader
```

Hasil build tampilan (`public/build`) sudah ada di repositori, jadi Node
tidak perlu dipasang di server.

## 3. `.env`

```bash
cp .env.example .env
php artisan key:generate
```

Isi minimal:

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://DOMAIN_ANDA

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=paketpas
DB_USERNAME=paketpas
DB_PASSWORD=sandi_dari_VPS.md

SESSION_DRIVER=database
```

Salin juga isian lain dari `.env` di hosting yang bukan soal database,
misalnya `MOBILE_APP_PUBLISH_TOKEN` (bagian 9 `DEPLOY.md`) dan pengaturan
surel. **`APP_KEY` ikut disalin dari hosting**, jangan memakai yang baru:
kunci itu dipakai mengenkripsi data dan sesi, dan kunci baru membuat
semua orang harus masuk ulang.

## 4. Izin folder

```bash
sudo chown -R $USER:www-data storage bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache
php artisan storage:link
```

## 5. Nginx

```bash
sudo cp docs/migrasi-postgresql/nginx-paketpas.conf /etc/nginx/sites-available/paketpas
sudo sed -i 's/DOMAIN_ANDA/domain-anda.com/g' /etc/nginx/sites-available/paketpas
sudo ln -s /etc/nginx/sites-available/paketpas /etc/nginx/sites-enabled/paketpas
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
```

Batas unggah 100 MB sudah ada di berkas itu (APK ±30 MB). Batas PHP
dinaikkan oleh `public/.user.ini`.

## 6. Coba sebelum domain dipindah

Dari komputer sendiri, arahkan domain ke IP VPS hanya untuk komputer itu
(berkas `hosts`: `IP_VPS domain-anda.com`), lalu buka situsnya lewat
`http://`. Sertifikat HTTPS baru bisa dibuat setelah DNS dipindah.

Pada gladi, isi database `paketpas` dengan salinan data (langkah 1 di
`README.md`), lalu cek halaman utama.

## 7. Setelah DNS mengarah ke VPS

```bash
sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d domain-anda.com -d www.domain-anda.com
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

Certbot memperpanjang sertifikat sendiri.

## Berkas unggahan

Foto absen, lampiran izin, gambar barang, dan APK tersimpan di folder
`storage/app` di hosting, bukan di database. Folder itu harus ikut
disalin ke `/var/www/paketpas/storage/app` pada hari pindah, setelah
aplikasi lama dihentikan supaya tidak ada unggahan yang tertinggal.
Contoh dengan rsync dari VPS (bila hosting punya SSH):

```bash
rsync -avz -e "ssh -p 65002" USER@IP_HOSTING:domains/DOMAIN/public_html/storage/app/ /var/www/paketpas/storage/app/
sudo chown -R $USER:www-data /var/www/paketpas/storage/app
```

Tanpa SSH: kompres folder itu di File Manager hPanel, unduh, lalu unggah
dan ekstrak di VPS.

## Yang menyambung ke alamat server

- **Aplikasi HP** dan **mesin absen sidik jari** mengirim ke alamat
  server. Bila diatur memakai nama domain, cukup DNS yang dipindah. Bila
  diatur memakai alamat IP hosting, ubah ke domain (atau IP VPS) di
  pengaturan masing-masing.
- **GitHub Actions** pengirim APK (`WMS_PUBLISH_URL`) tetap memakai domain,
  jadi tidak perlu diubah.

## Pembaruan berikutnya

```bash
cd /var/www/paketpas
php artisan down
git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan up
```

Ambil cadangan database (`backup-harian.sh`) sebelum pembaruan yang
mengubah tabel.
