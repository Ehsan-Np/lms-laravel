#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
: "${BACKUP_PATH:?Set BACKUP_PATH to a checksum-verified encrypted backup directory}"
: "${BACKUP_AGE_IDENTITY_FILE:?Set BACKUP_AGE_IDENTITY_FILE to the private age identity file}"
: "${RESTORE_DB_NAME:?Set RESTORE_DB_NAME to a disposable, empty database named restore_*}"
: "${RESTORE_DB_USERNAME:?Set RESTORE_DB_USERNAME for the disposable database}"
: "${RESTORE_DB_PASSWORD:?Set RESTORE_DB_PASSWORD for the disposable database}"
: "${RESTORE_APP_ROOT:?Set RESTORE_APP_ROOT to a separate staging copy of the same release}"
: "${RESTORE_DRILL_RECEIPT:?Set RESTORE_DRILL_RECEIPT to a private evidence file outside production/web root}"
RESTORE_DB_HOST="${RESTORE_DB_HOST:-127.0.0.1}"
RESTORE_DB_PORT="${RESTORE_DB_PORT:-3306}"
PHP_BIN="${PHP_BIN:-php}"

[[ "$RESTORE_DB_NAME" =~ ^restore_[A-Za-z0-9_]{1,55}$ ]] || { echo 'RESTORE_DB_NAME must begin with restore_ and use only letters, digits, and underscores.' >&2; exit 2; }
[[ -f "$BACKUP_PATH/SHA256SUMS" && -f "$BACKUP_PATH/database.sql.age" && -f "$BACKUP_PATH/private-storage.tar.gz.age" ]] || { echo 'Encrypted backup artifact set is incomplete (database or private files are missing).' >&2; exit 2; }
[[ -f "$BACKUP_AGE_IDENTITY_FILE" ]] || { echo 'Age identity file not found.' >&2; exit 2; }
[[ -f "$RESTORE_APP_ROOT/artisan" && -f "$RESTORE_APP_ROOT/vendor/autoload.php" && -f "$RESTORE_APP_ROOT/.env" ]] || { echo 'RESTORE_APP_ROOT must be a separate full application release with vendor/ and a staging .env.' >&2; exit 2; }
RESTORE_APP_ROOT="$(realpath "$RESTORE_APP_ROOT")"
ROOT="$(realpath "$ROOT")"
case "$RESTORE_APP_ROOT/" in "$ROOT/"*|"$ROOT/public/"*) echo 'RESTORE_APP_ROOT must be a separate tree outside the production application.' >&2; exit 2;; esac
mkdir -p "$(dirname "$RESTORE_DRILL_RECEIPT")"
RECEIPT_PARENT="$(realpath "$(dirname "$RESTORE_DRILL_RECEIPT")")"
case "$RECEIPT_PARENT/" in "$ROOT/"*|"$RESTORE_APP_ROOT/"*) echo 'Restore receipt must be stored outside production and staging application trees.' >&2; exit 2;; esac
[[ ! -e "$RESTORE_DRILL_RECEIPT" ]] || { echo 'Restore receipt path already exists; choose a new evidence file path.' >&2; exit 2; }
for tool in age mysql sha256sum tar python3 realpath "$PHP_BIN"; do command -v "$tool" >/dev/null || { echo "$tool is required." >&2; exit 127; }; done

(cd "$BACKUP_PATH" && sha256sum --check SHA256SUMS)
TMP="$(mktemp -d "${TMPDIR:-/tmp}/schoolyar-restore.XXXXXX")"
chmod 700 "$TMP"
cleanup() { rm -rf "$TMP"; }
trap cleanup EXIT INT TERM
"$PHP_BIN" "$ROOT/ops/write-mysql-client-file.php" restore "$TMP/mysql.cnf"

# Never overwrite an existing database. A dedicated disposable name is mandatory.
TABLES="$(mysql --defaults-extra-file="$TMP/mysql.cnf" --batch --skip-column-names -e 'SHOW TABLES')"
[[ -z "$TABLES" ]] || { echo 'Restore target database is not empty; refusing to overwrite it.' >&2; exit 2; }
echo "Restoring encrypted SQL into isolated database $RESTORE_DB_NAME."
age -d -i "$BACKUP_AGE_IDENTITY_FILE" "$BACKUP_PATH/database.sql.age" \
  | mysql --defaults-extra-file="$TMP/mysql.cnf"

age -d -i "$BACKUP_AGE_IDENTITY_FILE" -o "$TMP/private-storage.tar.gz" "$BACKUP_PATH/private-storage.tar.gz.age"
ARCHIVE_ARGS=("$TMP/private-storage.tar.gz")
if [[ -f "$BACKUP_PATH/custom-fonts.tar.gz.age" ]]; then
  age -d -i "$BACKUP_AGE_IDENTITY_FILE" -o "$TMP/custom-fonts.tar.gz" "$BACKUP_PATH/custom-fonts.tar.gz.age"
  ARCHIVE_ARGS+=("$TMP/custom-fonts.tar.gz")
else
  echo 'Warning: this is a legacy backup without custom font files; restored custom font faces will be unavailable.' >&2
fi
python3 - "${ARCHIVE_ARGS[@]}" <<'PY'
import sys, tarfile
for archive_path in sys.argv[1:]:
    archive = tarfile.open(archive_path, 'r:gz')
    for member in archive.getmembers():
        parts = member.name.split('/')
        if member.name.startswith('/') or '..' in parts or member.issym() or member.islnk() or member.isdev():
            raise SystemExit(f'Refusing unsafe archive member: {member.name!r}')
PY

PRIVATE_DIR="$RESTORE_APP_ROOT/storage/app/private"
mkdir -p "$PRIVATE_DIR"
chmod 700 "$PRIVATE_DIR"
EXISTING="$(find "$PRIVATE_DIR" -mindepth 1 ! -name .gitignore -print -quit)"
[[ -z "$EXISTING" ]] || { echo 'Staging private storage is not empty; refusing to mix restore data.' >&2; exit 2; }
tar -xzf "$TMP/private-storage.tar.gz" --no-same-owner --no-same-permissions -C "$PRIVATE_DIR"
if [[ -f "$TMP/custom-fonts.tar.gz" ]]; then
  FONT_DIR="$RESTORE_APP_ROOT/public/fonts/custom"
  mkdir -p "$FONT_DIR"
  FONT_EXISTING="$(find "$FONT_DIR" -mindepth 1 ! -name .gitkeep -print -quit)"
  [[ -z "$FONT_EXISTING" ]] || { echo 'Staging custom-font directory is not empty; refusing to mix restore data.' >&2; exit 2; }
  tar -xzf "$TMP/custom-fonts.tar.gz" --no-same-owner --no-same-permissions -C "$FONT_DIR"
fi

# These variables override only the isolated staging release's .env.
cd "$RESTORE_APP_ROOT"
export APP_ENV=production APP_DEBUG=false DB_CONNECTION=mysql DB_HOST="$RESTORE_DB_HOST" DB_PORT="$RESTORE_DB_PORT"
export DB_DATABASE="$RESTORE_DB_NAME" DB_USERNAME="$RESTORE_DB_USERNAME" DB_PASSWORD="$RESTORE_DB_PASSWORD"
export FILESYSTEM_DISK=private
"$PHP_BIN" artisan config:clear --no-ansi
"$PHP_BIN" artisan migrate --force --no-interaction --no-ansi
"$PHP_BIN" artisan migrate:status --no-ansi
"$PHP_BIN" artisan private-files:verify --no-ansi
MANIFEST_HASH="$(cd "$BACKUP_PATH" && sha256sum SHA256SUMS | awk '{print $1}')"
printf 'result=passed\nbackup_manifest_sha256=%s\nverified_at_utc=%s\nrestore_database=%s\n' "$MANIFEST_HASH" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$RESTORE_DB_NAME" > "$RESTORE_DRILL_RECEIPT"
chmod 600 "$RESTORE_DRILL_RECEIPT"
echo "Restore drill passed for isolated staging database $RESTORE_DB_NAME and private storage. The staging DB/files are intentionally retained for inspection; remove them after sign-off. Verify the staging HTTPS /up and /ready endpoints separately if a staging vhost is configured."
