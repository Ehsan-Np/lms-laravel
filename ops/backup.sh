#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
COMPOSE=(docker compose -f docker-compose.yml)
[[ "${PRODUCTION:-0}" == 1 ]] && COMPOSE+=(-f docker-compose.production.yml)
: "${BACKUP_AGE_RECIPIENT:?Set BACKUP_AGE_RECIPIENT (age public key); plaintext backups are intentionally unsupported}"
: "${BACKUP_DIR:?Set BACKUP_DIR to an encrypted, access-controlled backup destination}"
command -v age >/dev/null || { echo 'age is required on the backup host.' >&2; exit 127; }
command -v docker >/dev/null || { echo 'docker is required.' >&2; exit 127; }
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
OUT="$BACKUP_DIR/$STAMP"
mkdir -m 700 "$OUT"
cleanup() { rm -f "$OUT"/*.partial; }
trap cleanup EXIT

echo "Exporting MySQL transaction snapshot; no plaintext file is written to disk."
"${COMPOSE[@]}" exec -T db sh -ec 'exec mysqldump --single-transaction --quick --routines --triggers --events --hex-blob --default-character-set=utf8mb4 --user="$MYSQL_USER" --password="$(cat /run/secrets/db_password)" "$MYSQL_DATABASE"' \
  | age -r "$BACKUP_AGE_RECIPIENT" -o "$OUT/database.sql.age.partial"
mv "$OUT/database.sql.age.partial" "$OUT/database.sql.age"

echo "Archiving encrypted private uploads; no plaintext archive is written to disk."
"${COMPOSE[@]}" run --rm --no-deps --entrypoint sh app -ec 'tar -C /var/www/html/storage/app/private -czf - .' \
  | age -r "$BACKUP_AGE_RECIPIENT" -o "$OUT/private-storage.tar.gz.age.partial"
mv "$OUT/private-storage.tar.gz.age.partial" "$OUT/private-storage.tar.gz.age"

echo "Archiving encrypted custom font uploads; no plaintext archive is written to disk."
"${COMPOSE[@]}" run --rm --no-deps --entrypoint sh app -ec 'tar -C /var/www/html/public/fonts/custom -czf - .' \
  | age -r "$BACKUP_AGE_RECIPIENT" -o "$OUT/custom-fonts.tar.gz.age.partial"
mv "$OUT/custom-fonts.tar.gz.age.partial" "$OUT/custom-fonts.tar.gz.age"
( cd "$OUT" && sha256sum database.sql.age private-storage.tar.gz.age custom-fonts.tar.gz.age > SHA256SUMS )
chmod 600 "$OUT"/*
trap - EXIT
echo "Encrypted backup created: $OUT"
echo "Copy this directory to an off-host immutable location. Verify with ops/restore-drill.sh before treating it as a usable backup."
