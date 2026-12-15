#!/usr/bin/env bash
# Cadangan harian database Paketpas. Pasang di cron akun postgres:
#   sudo crontab -u postgres -e
#   30 2 * * * /opt/paketpas/backup-harian.sh >> /var/log/paketpas-backup.log 2>&1
set -euo pipefail
DB="${DB:-paketpas}"
DIR="${DIR:-/var/backups/paketpas}"
SIMPAN_HARI="${SIMPAN_HARI:-14}"

mkdir -p "$DIR"
file="$DIR/$DB-$(date +%Y%m%d-%H%M).dump"
pg_dump --format=custom --no-owner --dbname="$DB" --file="$file.tmp"
mv "$file.tmp" "$file"
# Pastikan berkasnya bisa dibaca kembali sebelum cadangan lama dihapus.
pg_restore --list "$file" > /dev/null
find "$DIR" -name "$DB-*.dump" -mtime +"$SIMPAN_HARI" -delete
echo "$(date '+%F %T') ok $file $(du -h "$file" | cut -f1)"
