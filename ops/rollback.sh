#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
[[ -f .env && "$(stat -c '%a' .env 2>/dev/null || stat -f '%Lp' .env)" == 600 ]] || { echo 'A mode-0600 .env is required.' >&2; exit 2; }
command -v docker >/dev/null && command -v curl >/dev/null && command -v python3 >/dev/null || { echo 'docker, curl, and python3 are required.' >&2; exit 127; }
CURRENT="$ROOT/ops/releases/current.env"
PREVIOUS="$ROOT/ops/releases/previous.env"
[[ -r "$CURRENT" && -r "$PREVIOUS" ]] || { echo 'Current/previous release manifests are missing.' >&2; exit 2; }
[[ "${CONFIRM_APP_ROLLBACK:-}" == 'ROLLBACK-APPLICATION-ONLY' ]] || { echo 'Set CONFIRM_APP_ROLLBACK=ROLLBACK-APPLICATION-ONLY after checking migration compatibility.' >&2; exit 2; }
COMPOSE=(docker compose --env-file .env --env-file "$PREVIOUS" -f docker-compose.yml -f docker-compose.production.yml)
"${COMPOSE[@]}" config --quiet
eval "$(python3 "$ROOT/ops/load-compose-env.py" "$ROOT" "$PREVIOUS")"
[[ "${APP_URL:-}" == https://* && "${APP_DOMAIN:-}" != '' ]] || { echo 'Resolved rollback config must use HTTPS and set APP_DOMAIN.' >&2; exit 2; }
"${COMPOSE[@]}" up -d --no-build app web queue scheduler proxy
"${COMPOSE[@]}" exec -T queue php artisan queue:restart
for attempt in $(seq 1 30); do
  if curl --fail --silent --max-time 5 "$APP_URL/up" >/dev/null && curl --fail --silent --max-time 5 "$APP_URL/ready" >/dev/null; then
    mv "$CURRENT" "$ROOT/ops/releases/failed-$(date -u +%Y%m%dT%H%M%SZ).env"
    cp -p "$PREVIOUS" "$CURRENT"
    echo 'Previous application/web image restored and HTTPS /up + /ready are healthy. Database schema was intentionally not rolled back.'
    exit 0
  fi
  sleep 2
done
echo 'Rollback image is not healthy. Preserve logs and restore data only through the documented backup recovery procedure.' >&2
exit 1
