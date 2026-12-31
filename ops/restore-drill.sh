#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
: "${BACKUP_PATH:?Set BACKUP_PATH to the directory containing encrypted artifacts}"
: "${BACKUP_AGE_IDENTITY:?Set BACKUP_AGE_IDENTITY to the private age identity file}"
: "${RESTORE_PROJECT:?Set a unique RESTORE_PROJECT name; this drill creates and destroys isolated Docker volumes}"
: "${APP_KEY_FILE:?Set APP_KEY_FILE to the original application key secret file; required to validate encrypted private data}"
[[ "$RESTORE_PROJECT" =~ ^[a-z0-9][a-z0-9_-]{2,40}$ ]] || { echo 'RESTORE_PROJECT must be a safe Docker project slug.' >&2; exit 2; }
[[ "$RESTORE_PROJECT" != production* ]] || { echo 'Refusing production-prefixed restore project.' >&2; exit 2; }
[[ -f "$BACKUP_PATH/SHA256SUMS" && -f "$BACKUP_PATH/database.sql.age" && -f "$BACKUP_PATH/private-storage.tar.gz.age" ]] || { echo 'Backup artifact set is incomplete (database or private files are missing).' >&2; exit 2; }
command -v age >/dev/null && command -v docker >/dev/null || { echo 'age and docker are required.' >&2; exit 127; }

TMP="$(mktemp -d)"
chmod 700 "$TMP"
openssl rand -hex 32 > "$TMP/db_password"
openssl rand -hex 40 > "$TMP/db_root_password"
openssl rand -hex 32 > "$TMP/redis_password"
chmod 600 "$TMP"/*
export DB_PASSWORD_FILE="$TMP/db_password" DB_ROOT_PASSWORD_FILE="$TMP/db_root_password" REDIS_PASSWORD_FILE="$TMP/redis_password"
export APP_KEY_FILE
export DB_DATABASE="${DB_DATABASE:-schoolyar_restore}" DB_USERNAME="${DB_USERNAME:-schoolyar_restore}"
export APP_URL="http://127.0.0.1:${RESTORE_HTTP_PORT:-18080}" WEB_PORT="${RESTORE_HTTP_PORT:-18080}"
export APP_ENV=production APP_DEBUG=false
COMPOSE=(docker compose -p "$RESTORE_PROJECT" -f "$ROOT/docker-compose.yml" -f "$ROOT/docker-compose.local.yml")
CLEANED=0
cleanup() {
  local status=$?
  if [[ "$CLEANED" == 0 ]]; then
    echo "Tearing down isolated restore environment $RESTORE_PROJECT (including temporary volumes)."
    "${COMPOSE[@]}" down --volumes --remove-orphans || true
  fi
  rm -rf "$TMP"
  exit "$status"
}
trap cleanup EXIT INT TERM

(cd "$BACKUP_PATH" && sha256sum --check SHA256SUMS)
age -d -i "$BACKUP_AGE_IDENTITY" -o "$TMP/database.sql" "$BACKUP_PATH/database.sql.age"
age -d -i "$BACKUP_AGE_IDENTITY" -o "$TMP/private-storage.tar.gz" "$BACKUP_PATH/private-storage.tar.gz.age"
tar -tzf "$TMP/private-storage.tar.gz" >/dev/null
if [[ -f "$BACKUP_PATH/custom-fonts.tar.gz.age" ]]; then
  age -d -i "$BACKUP_AGE_IDENTITY" -o "$TMP/custom-fonts.tar.gz" "$BACKUP_PATH/custom-fonts.tar.gz.age"
  tar -tzf "$TMP/custom-fonts.tar.gz" >/dev/null
else
  echo 'Warning: this is a legacy backup without custom font files; restored custom font faces will be unavailable.' >&2
fi

# Unique Compose project name guarantees fresh volumes/networks. No production overlay or ports are reused.
"${COMPOSE[@]}" up -d --wait db redis
"${COMPOSE[@]}" exec -T db sh -ec 'until mysqladmin ping --silent --user="$MYSQL_USER" --password="$(cat /run/secrets/db_password)"; do sleep 2; done'
"${COMPOSE[@]}" exec -T db sh -ec 'exec mysql --user="$MYSQL_USER" --password="$(cat /run/secrets/db_password)" "$MYSQL_DATABASE"' < "$TMP/database.sql"
"${COMPOSE[@]}" run --rm --no-deps --entrypoint sh app -ec 'tar -xzf - -C /var/www/html/storage/app/private' < "$TMP/private-storage.tar.gz"
if [[ -f "$TMP/custom-fonts.tar.gz" ]]; then
  "${COMPOSE[@]}" run --rm --no-deps --entrypoint sh app -ec 'tar -xzf - -C /var/www/html/public/fonts/custom' < "$TMP/custom-fonts.tar.gz"
fi
"${COMPOSE[@]}" run --rm --no-deps app php artisan migrate --force --no-interaction --no-ansi
"${COMPOSE[@]}" run --rm --no-deps app php artisan migrate:status --no-ansi
"${COMPOSE[@]}" run --rm --no-deps app php artisan about --only=environment --no-ansi
"${COMPOSE[@]}" run --rm --no-deps app php artisan private-files:verify --no-ansi

# Boot the HTTP stack in the isolated project and check Laravel's liveness endpoint.
"${COMPOSE[@]}" up -d --wait app web
curl --fail --silent --show-error "http://127.0.0.1:${RESTORE_HTTP_PORT:-18080}/ready" >/dev/null

CLEANED=1
"${COMPOSE[@]}" down --volumes --remove-orphans
trap - EXIT INT TERM
rm -rf "$TMP"
echo 'Restore drill passed: encrypted artifacts verified, schema readable, private archive mounted, HTTP /ready healthy; isolated volumes were removed.'
