#!/usr/bin/env bash
# Bandingkan jumlah baris tiap tabel antara MySQL lama dan PostgreSQL baru.
# Pakai: MYSQL="mysql -uUSER -pSANDI NAMA_DB" PSQL="psql -At -U postgres -d paketpas" ./cek-jumlah-baris.sh
set -euo pipefail
beda=0
for t in $($MYSQL -N -e "SHOW TABLES"); do
    case "$t" in migrations|cache|cache_locks|sessions) continue ;; esac
    m=$($MYSQL -N -e "SELECT COUNT(*) FROM \`$t\`")
    p=$($PSQL -c "SELECT COUNT(*) FROM \"$t\"")
    if [ "$m" != "$p" ]; then echo "BEDA  $t  mysql=$m  pgsql=$p"; beda=1; else echo "ok    $t  $m"; fi
done
exit $beda
