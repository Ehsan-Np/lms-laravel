#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
: "${APP_ROOT:?Set APP_ROOT to the shared-host deployment root}"
: "${PUBLIC_DOCROOT:?Set PUBLIC_DOCROOT to APP_ROOT/current/public}"
: "${CONFIRM_FORWARD_ONLY_MIGRATIONS:?Set CONFIRM_FORWARD_ONLY_MIGRATIONS=YES-I-REVIEWED-FORWARD-MIGRATIONS after verifying compatibility}"
[[ "$CONFIRM_FORWARD_ONLY_MIGRATIONS" == 'YES-I-REVIEWED-FORWARD-MIGRATIONS' ]] || { echo 'Confirmation value did not match.' >&2; exit 2; }
PHP_BIN="${PHP_BIN:-php}"
APP_ROOT="$(realpath "$APP_ROOT")"
LOCK="$APP_ROOT/.deploy.lock"
mkdir "$LOCK" 2>/dev/null || { echo 'Another deployment/rollback appears active.' >&2; exit 2; }
trap 'rmdir "$LOCK" 2>/dev/null || true' EXIT INT TERM
CURRENT="$APP_ROOT/current"
PREVIOUS="$APP_ROOT/previous"
[[ "$PUBLIC_DOCROOT" == "$CURRENT/public" ]] || { echo "Document root must remain $CURRENT/public" >&2; exit 2; }
[[ -L "$CURRENT" && -L "$PREVIOUS" ]] || { echo 'Current/previous release symlinks are missing.' >&2; exit 2; }
CURRENT_TARGET="$(readlink -f "$CURRENT")"
PREVIOUS_TARGET="$(readlink -f "$PREVIOUS")"
[[ -f "$CURRENT_TARGET/artisan" && -f "$PREVIOUS_TARGET/artisan" ]] || { echo 'A release target is incomplete.' >&2; exit 2; }
for tool in "$PHP_BIN" curl ln mv; do command -v "$tool" >/dev/null || { echo "$tool is required." >&2; exit 127; }; done

APP_URL="$(cd "$CURRENT_TARGET" && "$PHP_BIN" -r 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo config("app.url");')"
[[ "$APP_URL" == https://* ]] || { echo 'Current release APP_URL must use HTTPS.' >&2; exit 2; }
(cd "$CURRENT_TARGET" && "$PHP_BIN" artisan down --retry=60 --no-ansi)
ln -s "$PREVIOUS_TARGET" "$APP_ROOT/.rollback-current-$$"
mv -Tf "$APP_ROOT/.rollback-current-$$" "$CURRENT"
if (cd "$PREVIOUS_TARGET" && "$PHP_BIN" artisan up --no-ansi) \
  && curl --fail --silent --show-error --max-time 10 "$APP_URL/up" >/dev/null \
  && curl --fail --silent --show-error --max-time 10 "$APP_URL/ready" >/dev/null; then
  ln -s "$CURRENT_TARGET" "$APP_ROOT/.rollback-previous-$$"
  mv -Tf "$APP_ROOT/.rollback-previous-$$" "$PREVIOUS"
  echo 'Previous application code restored and readiness checks passed. Database schema was not rolled back; preserve both releases and verify queue/scheduler operation.'
  exit 0
fi

# Failed rollback: return the current pointer to the original code but leave it in maintenance mode.
(cd "$PREVIOUS_TARGET" && "$PHP_BIN" artisan down --retry=60 --no-ansi) || true
ln -s "$CURRENT_TARGET" "$APP_ROOT/.rollback-recovery-$$"
mv -Tf "$APP_ROOT/.rollback-recovery-$$" "$CURRENT"
echo 'Rollback target failed health checks. Original code pointer restored, site remains in maintenance mode; inspect logs and recover from the tested backup plan.' >&2
exit 1
