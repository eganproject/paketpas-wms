#!/usr/bin/env bash
#
# Update Paketpas di VPS dengan satu perintah: `update-paketpas` (sebagai root).
#
# Pasang sekali (lihat DEPLOY.md bagian "Update sekali jalan"):
#   ln -sf /var/www/paketpas/deploy/update-paketpas.sh /usr/local/bin/update-paketpas
#
# Urutan: backup database -> maintenance -> git pull -> composer -> migrate ->
# build frontend (bila berubah) -> cache -> restart worker -> susul jurnal ->
# online. Gagal di tengah jalan: berhenti, situs TETAP maintenance supaya
# tidak setengah jadi; perbaiki lalu jalankan lagi, atau `php artisan up`.
#
# Pilihan:
#   --build-frontend   paksa build frontend walau tidak ada perubahan
#   --skip-backup      lewati backup database
#   --rebuild-journals jurnal otomatis semua klien dibangun ulang penuh
#                      (accounting:catch-up --force), mis. sesudah aturan
#                      jurnal berubah
# Bisa diubah lewat variabel lingkungan: APP_DIR, APP_USER, WORKER, BACKUP_DIR.

set -Eeuo pipefail

APP_DIR="${APP_DIR:-/var/www/paketpas}"
APP_USER="${APP_USER:-paketpas}"
WORKER="${WORKER:-paketpas-worker:*}"
BACKUP_DIR="${BACKUP_DIR:-/root/backup-paketpas}"

# Skrip ini ikut berubah saat git pull; jalankan dari salinan supaya bash
# tidak membaca berkas yang sedang ditimpa.
if [ -z "${PAKETPAS_UPDATE_COPY:-}" ]; then
  copy="$(mktemp /tmp/update-paketpas.XXXXXX.sh)"
  cp "$(readlink -f "$0")" "$copy"
  PAKETPAS_UPDATE_COPY=1 exec bash "$copy" "$@"
fi

FORCE_FRONTEND=0
SKIP_BACKUP=0
REBUILD_JOURNALS=0
for arg in "$@"; do
  case "$arg" in
    --build-frontend) FORCE_FRONTEND=1 ;;
    --skip-backup) SKIP_BACKUP=1 ;;
    --rebuild-journals) REBUILD_JOURNALS=1 ;;
    *) echo "Pilihan tidak dikenal: $arg" >&2; exit 2 ;;
  esac
done

if [ "$(id -u)" -ne 0 ]; then
  echo "Jalankan sebagai root (sudo update-paketpas)." >&2
  exit 1
fi

step() { echo; echo "==> $*"; }
as_app() { sudo -u "$APP_USER" -H bash -lc "cd '$APP_DIR' && $*"; }

trap 'echo; echo "!! GAGAL di langkah di atas. Situs masih mode maintenance."; echo "   Kirim output ini, atau setelah diperbaiki jalankan lagi update-paketpas."; echo "   Untuk membuka situs tanpa melanjutkan: sudo -u $APP_USER php $APP_DIR/artisan up"' ERR

cd "$APP_DIR"

if [ "$SKIP_BACKUP" -eq 0 ]; then
  step "Backup database"
  mkdir -p "$BACKUP_DIR"
  chmod 700 "$BACKUP_DIR"
  stamp="$(date +%Y%m%d-%H%M%S)"
  db_conn="$(grep -E '^DB_CONNECTION=' .env | cut -d= -f2- | tr -d '"' || true)"
  db_name="$(grep -E '^DB_DATABASE=' .env | cut -d= -f2- | tr -d '"' || true)"
  db_name="${db_name:-paketpas}"
  if [ "$db_conn" = "pgsql" ]; then
    sudo -u postgres pg_dump -Fc "$db_name" > "$BACKUP_DIR/$db_name-$stamp.dump"
    echo "   $BACKUP_DIR/$db_name-$stamp.dump"
  else
    mysqldump --single-transaction "$db_name" | gzip > "$BACKUP_DIR/$db_name-$stamp.sql.gz"
    echo "   $BACKUP_DIR/$db_name-$stamp.sql.gz"
  fi
  # Simpan 10 backup terakhir saja.
  ls -1t "$BACKUP_DIR"/"$db_name"-* 2>/dev/null | tail -n +11 | xargs -r rm -f
fi

step "Mode maintenance"
as_app "php artisan down --retry=60"

step "Ambil kode terbaru"
old_head="$(as_app 'git rev-parse HEAD')"
as_app "git pull --ff-only"
new_head="$(as_app 'git rev-parse HEAD')"
if [ "$old_head" = "$new_head" ]; then
  echo "   Tidak ada commit baru ($new_head)."
else
  echo "   $old_head -> $new_head"
  as_app "git log --oneline $old_head..$new_head | head -30"
fi

step "Composer"
as_app "composer install --no-dev --optimize-autoloader --no-interaction"

step "Migrasi database"
as_app "php artisan migrate --force"

frontend_changed="$(as_app "git diff --name-only $old_head $new_head -- frontend | head -1")"
if [ "$FORCE_FRONTEND" -eq 1 ] || [ -n "$frontend_changed" ] || [ ! -d "$APP_DIR/storage/frontend" ]; then
  step "Build tampilan admin (Next.js)"
  as_app "cd frontend && npm ci && env NEXT_TELEMETRY_DISABLED=1 npm run build"
else
  step "Tampilan admin tidak berubah, build dilewati (--build-frontend untuk memaksa)"
fi

step "Cache konfigurasi & rute"
as_app "php artisan config:cache && php artisan route:cache && php artisan view:clear"

step "Restart worker antrean"
supervisorctl restart "$WORKER"

step "Susul jurnal akuntansi"
if [ "$REBUILD_JOURNALS" -eq 1 ]; then
  as_app "php artisan accounting:catch-up --force"
else
  as_app "php artisan accounting:catch-up"
fi

step "Online lagi"
as_app "php artisan up"

trap - ERR
echo
echo "SELESAI. Paketpas sudah versi $new_head."
