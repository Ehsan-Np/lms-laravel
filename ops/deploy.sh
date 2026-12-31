#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
[[ -f .env ]] || { echo 'Missing .env; copy .env.example and configure secret-file paths.' >&2; exit 2; }
[[ "$(stat -c '%a' .env 2>/dev/null || stat -f '%Lp' .env)" == 600 ]] || { echo '.env must be mode 0600.' >&2; exit 2; }
: "${BACKUP_AGE_RECIPIENT:?Export BACKUP_AGE_RECIPIENT (age public key) before deployment}"
: "${BACKUP_DIR:?Export BACKUP_DIR (off-host encrypted backup destination) before deployment}"
command -v docker >/dev/null && command -v curl >/dev/null && command -v python3 >/dev/null || { echo 'docker, curl, and python3 are required.' >&2; exit 127; }

RELEASE_ID="${RELEASE_ID:-$(git rev-parse --short=12 HEAD 2>/dev/null || date -u +%Y%m%dT%H%M%SZ)}"
[[ "$RELEASE_ID" =~ ^[A-Za-z0-9._-]{4,40}$ ]] || { echo 'Unsafe RELEASE_ID.' >&2; exit 2; }
RELEASE_DIR="$ROOT/ops/releases"
mkdir -p "$RELEASE_DIR"
chmod 700 "$RELEASE_DIR"
CURRENT="$RELEASE_DIR/current.env"
PREVIOUS="$RELEASE_DIR/previous.env"
NEXT="$RELEASE_DIR/.next.env"
printf 'APP_IMAGE=schoolyar/lms-app:%s\nWEB_IMAGE=schoolyar/lms-web:%s\n' "$RELEASE_ID" "$RELEASE_ID" > "$NEXT"
chmod 600 "$NEXT"
COMPOSE=(docker compose --env-file .env --env-file "$NEXT" -f docker-compose.yml -f docker-compose.production.yml)

"${COMPOSE[@]}" config --quiet
eval "$(python3 "$ROOT/ops/load-compose-env.py" "$ROOT" "$NEXT")"
[[ "${APP_URL:-}" == https://* && -n "${APP_DOMAIN:-}" ]] || { echo 'Resolved production APP_URL must use HTTPS and APP_DOMAIN must be set in .env.' >&2; exit 2; }
[[ "${APP_DEBUG:-true}" == false && "${SESSION_SECURE_COOKIE:-false}" == true ]] || { echo 'Resolved production config must set APP_DEBUG=false and SESSION_SECURE_COOKIE=true.' >&2; exit 2; }
: "${APP_KEY_FILE:?Resolved Compose config is missing the persistent app-key secret file path}"
[[ -r "$APP_KEY_FILE" ]] || { echo "Application key secret file is unreadable: $APP_KEY_FILE" >&2; exit 2; }
# Encrypted DB and private-file snapshot is mandatory before any schema mutation.
PRODUCTION=1 "$ROOT/ops/backup.sh"
"${COMPOSE[@]}" build --pull app web
"${COMPOSE[@]}" up -d --wait db redis
"${COMPOSE[@]}" run --rm --no-deps app php artisan migrate --force --no-interaction

[[ ! -f "$CURRENT" ]] || cp -p "$CURRENT" "$PREVIOUS"
mv "$NEXT" "$CURRENT"
COMPOSE=(docker compose --env-file .env --env-file "$CURRENT" -f docker-compose.yml -f docker-compose.production.yml)
if ! "${COMPOSE[@]}" up -d --no-build --remove-orphans --wait app web queue scheduler proxy; then
  echo 'Release failed health checks. Application image rollback is available with ops/rollback.sh; DB migrations were not automatically rolled back.' >&2
  exit 1
fi
"${COMPOSE[@]}" exec -T queue php artisan queue:restart
for attempt in $(seq 1 30); do
  if curl --fail --silent --show-error --max-time 5 "$APP_URL/up" >/dev/null && curl --fail --silent --show-error --max-time 5 "$APP_URL/ready" >/dev/null; then break; fi
  [[ "$attempt" -lt 30 ]] || { echo 'HTTPS /up did not become healthy.' >&2; exit 1; }
  sleep 2
done
"${COMPOSE[@]}" ps
printf 'Deployment %s passed container healthchecks and HTTPS /up + /ready. Verify a real read-only login/critical smoke flow before closing the change window.\n' "$RELEASE_ID"
