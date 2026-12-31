#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
PHP_BIN="${PHP_BIN:-php}"
: "${BACKUP_DIR:?Set BACKUP_DIR outside the application/document root}"
: "${BACKUP_REMOTE:?Set BACKUP_REMOTE to an off-host rclone remote, e.g. remote:schoolyar/lms}"
: "${BACKUP_AGE_RECIPIENT:?Set the age public-key recipient}"
for tool in "$PHP_BIN" mysqldump age rclone tar sha256sum realpath; do command -v "$tool" >/dev/null || { echo "$tool is required for encrypted shared-host backups." >&2; exit 127; }; done

mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"
BACKUP_DIR="$(realpath "$BACKUP_DIR")"
case "$BACKUP_DIR/" in "$ROOT/"*|"$ROOT/public/"*) echo 'BACKUP_DIR must be outside the application and web document root.' >&2; exit 2;; esac
TMP="$(mktemp -d "${TMPDIR:-/tmp}/schoolyar-backup.XXXXXX")"
chmod 700 "$TMP"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
OUT="$BACKUP_DIR/$STAMP"
mkdir -m 700 "$OUT"
cleanup() { rm -rf "$TMP"; rm -f "$OUT"/*.partial; }
trap cleanup EXIT INT TERM

"$PHP_BIN" "$ROOT/ops/write-mysql-client-file.php" app "$TMP/mysql.cnf"
echo 'Writing encrypted MySQL snapshot; plaintext SQL is streamed, not stored on disk.'
mysqldump --defaults-extra-file="$TMP/mysql.cnf" --single-transaction --quick --hex-blob --default-character-set=utf8mb4 --no-tablespaces \
  | age -r "$BACKUP_AGE_RECIPIENT" -o "$OUT/database.sql.age.partial"
mv "$OUT/database.sql.age.partial" "$OUT/database.sql.age"

echo 'Writing encrypted private-file archive; plaintext archive is streamed, not stored on disk.'
tar -C "$ROOT/storage/app/private" -czf - . \
  | age -r "$BACKUP_AGE_RECIPIENT" -o "$OUT/private-storage.tar.gz.age.partial"
mv "$OUT/private-storage.tar.gz.age.partial" "$OUT/private-storage.tar.gz.age"

echo 'Writing encrypted custom-font archive; plaintext archive is streamed, not stored on disk.'
tar -C "$ROOT/public/fonts/custom" -czf - . \
  | age -r "$BACKUP_AGE_RECIPIENT" -o "$OUT/custom-fonts.tar.gz.age.partial"
mv "$OUT/custom-fonts.tar.gz.age.partial" "$OUT/custom-fonts.tar.gz.age"
(cd "$OUT" && sha256sum database.sql.age private-storage.tar.gz.age custom-fonts.tar.gz.age > SHA256SUMS)
chmod 600 "$OUT"/*
(cd "$OUT" && sha256sum --check SHA256SUMS)
rclone copy "$OUT" "$BACKUP_REMOTE/$STAMP" --immutable
rclone check "$OUT" "$BACKUP_REMOTE/$STAMP" --one-way
MANIFEST_HASH="$(cd "$OUT" && sha256sum SHA256SUMS | awk '{print $1}')"
printf 'remote=%s/%s\nbackup_manifest_sha256=%s\nverified_at_utc=%s\n' "$BACKUP_REMOTE" "$STAMP" "$MANIFEST_HASH" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$OUT/OFFHOST_VERIFIED"
chmod 600 "$OUT/OFFHOST_VERIFIED"
rclone copyto "$OUT/OFFHOST_VERIFIED" "$BACKUP_REMOTE/$STAMP/OFFHOST_VERIFIED" --immutable
rclone check "$OUT" "$BACKUP_REMOTE/$STAMP" --one-way
printf 'Encrypted backup and off-host verification complete: %s\nRemote: %s/%s\n' "$OUT" "$BACKUP_REMOTE" "$STAMP"
