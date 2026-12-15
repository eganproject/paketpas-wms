# Memasang PostgreSQL di VPS

Untuk Ubuntu 24.04 (PostgreSQL 16 dari repositori bawaan). Di Ubuntu 22.04
paket bawaannya PostgreSQL 14, juga cukup.

## Pilihan letak

**Disarankan: aplikasi dan PostgreSQL di VPS yang sama.** PostgreSQL cukup
mendengar `127.0.0.1`, tidak ada port database yang terbuka ke internet,
dan setiap query tidak perlu menyeberang jaringan. Laporan seperti laporan
pemilik menjalankan banyak query per halaman, jadi jarak ke database
terasa.

Bila aplikasi tetap di shared hosting dan hanya database yang di VPS,
lihat bagian "Database diakses dari server lain" di bawah. Ini lebih lambat
dan port 5432 harus dibuka, jadi pakai hanya sementara.

## 1. Pasang

```bash
sudo apt update
sudo apt install -y postgresql postgresql-contrib php-pgsql pgloader
sudo systemctl enable --now postgresql
psql --version
php -m | grep pdo_pgsql
```

Bila PHP-FPM sudah jalan, muat ulang supaya ekstensi baru terbaca:
`sudo systemctl reload php8.3-fpm` (sesuaikan versinya).

## 2. Akun dan database aplikasi

```bash
sudo -u postgres psql <<'SQL'
CREATE ROLE paketpas LOGIN PASSWORD 'GANTI_SANDI_PANJANG';
CREATE DATABASE paketpas OWNER paketpas
  TEMPLATE template0 ENCODING 'UTF8'
  LOCALE_PROVIDER icu ICU_LOCALE 'und' LOCALE 'C.UTF-8';
SQL
```

`ICU_LOCALE 'und'` membuat urutan nama mirip MySQL sekarang (`apel, ayam,
Bola, Zebra`). Tanpa itu, huruf besar diurutkan lebih dulu (`Bola, Zebra,
apel, ayam`). Pilihan ini butuh PostgreSQL 15 ke atas; di PostgreSQL 14,
jalankan `sudo locale-gen en_US.UTF-8` lalu pakai
`LC_COLLATE 'en_US.UTF-8' LC_CTYPE 'en_US.UTF-8'`.

Akun `paketpas` bukan superuser: aplikasi tidak butuh lebih dari itu.
Proses salin data dengan pgloader memakai akun `postgres` (lihat
`README.md`), karena butuh mematikan trigger sementara.

Sandi dibuat dengan `openssl rand -base64 24`, lalu diisi ke `.env`
aplikasi sebagai `DB_PASSWORD`.

## 3. Hanya dari dalam VPS

Bawaan Ubuntu sudah aman: PostgreSQL hanya mendengar `localhost`. Pastikan:

```bash
sudo -u postgres psql -Atc "SHOW listen_addresses"   # harus: localhost
sudo ss -ltnp | grep 5432                            # hanya 127.0.0.1
```

`.env` aplikasi:

```env
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=paketpas
DB_USERNAME=paketpas
DB_PASSWORD=sandi_tadi
DB_SSLMODE=prefer
```

## 4. Pengaturan memori

Untuk VPS 2–4 GB RAM yang juga menjalankan aplikasi, buat
`/etc/postgresql/16/main/conf.d/paketpas.conf`:

```ini
shared_buffers = 512MB        # ±25% RAM untuk 2 GB; 1GB untuk 4 GB
effective_cache_size = 1GB    # ±50% RAM
work_mem = 16MB
maintenance_work_mem = 128MB
max_connections = 50
```

Lalu `sudo systemctl restart postgresql`.

## 5. Cadangan harian

`backup-harian.sh` membuat cadangan, memastikan berkasnya bisa dibaca,
dan menghapus cadangan yang lebih tua dari 14 hari.

```bash
sudo mkdir -p /opt/paketpas /var/backups/paketpas
sudo cp backup-harian.sh /opt/paketpas/
sudo chown postgres: /var/backups/paketpas
sudo touch /var/log/paketpas-backup.log && sudo chown postgres: /var/log/paketpas-backup.log
sudo crontab -u postgres -e
# tambahkan baris:
30 2 * * * /opt/paketpas/backup-harian.sh >> /var/log/paketpas-backup.log 2>&1
```

Cadangan yang hanya ada di VPS yang sama ikut hilang bila VPS rusak. Salin
berkas `.dump` terbaru ke tempat lain secara berkala (komputer sendiri,
Google Drive, atau penyimpanan objek).

Memulihkan cadangan ke database kosong:

```bash
sudo -u postgres createdb -O paketpas -T template0 paketpas_pulih
sudo -u postgres pg_restore --no-owner --role=paketpas -d paketpas_pulih /var/backups/paketpas/paketpas-YYYYMMDD-HHMM.dump
```

Coba pulihkan sekali setelah cron jalan pertama kali. Cadangan yang belum
pernah dicoba dipulihkan belum bisa dipercaya.

## Database diakses dari server lain

Hanya bila aplikasi tidak di VPS yang sama.

1. `/etc/postgresql/16/main/conf.d/paketpas.conf`: tambahkan
   `listen_addresses = '*'` dan `ssl = on`.
2. `/etc/postgresql/16/main/pg_hba.conf`, satu baris untuk alamat IP
   server aplikasi saja:
   `hostssl paketpas paketpas IP_SERVER_APLIKASI/32 scram-sha-256`
3. Firewall hanya membuka 5432 untuk IP itu:
   `sudo ufw allow from IP_SERVER_APLIKASI to any port 5432 proto tcp`
4. `sudo systemctl restart postgresql`, lalu di `.env` aplikasi:
   `DB_HOST=IP_VPS` dan `DB_SSLMODE=require`.

Shared hosting sering tidak punya IP keluar yang tetap. Bila begitu,
pindahkan aplikasinya ke VPS juga daripada membuka 5432 ke semua alamat.
