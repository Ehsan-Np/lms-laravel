#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
SOURCE="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${PHP_BIN:-php}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
: "${APP_ROOT:?Set APP_ROOT to a private directory outside the web document root}"
: "${PUBLIC_DOCROOT:?Set PUBLIC_DOCROOT to APP_ROOT/current/public as configured in the hosting panel}"
: "${BACKUP_PATH:?Set BACKUP_PATH to the encrypted, off-host-verified backup directory}"
: "${RESTORE_DRILL_RECEIPT:?Set RESTORE_DRILL_RECEIPT from a successful isolated restore drill of this exact backup}"
: "${RELEASE_ID:?Set a unique safe RELEASE_ID}"
[[ "$RELEASE_ID" =~ ^[A-Za-z0-9._-]{4,40}$ ]] || { echo 'Unsafe RELEASE_ID.' >&2; exit 2; }
for tool in "$PHP_BIN" tar realpath curl ln mv sha256sum; do command -v "$tool" >/dev/null || { echo "$tool is required." >&2; exit 127; }; done

mkdir -p "$APP_ROOT/releases" "$APP_ROOT/shared"
APP_ROOT="$(realpath "$APP_ROOT")"
case "$APP_ROOT/" in "$SOURCE/"*) echo 'APP_ROOT must be outside the source release tree.' >&2; exit 2;; esac
[[ ! -e "$APP_ROOT/current" || -L "$APP_ROOT/current" ]] || { echo 'Existing current path is not a release symlink; migrate its .env/storage into shared/ first.' >&2; exit 2; }
SHARED="$APP_ROOT/shared"
CURRENT="$APP_ROOT/current"
PREVIOUS="$APP_ROOT/previous"
NEW="$APP_ROOT/releases/$RELEASE_ID"
[[ ! -e "$NEW" ]] || { echo "Release already exists: $NEW" >&2; exit 2; }
[[ "$PUBLIC_DOCROOT" == "$CURRENT/public" ]] || { echo "The hosting panel document root must be exactly $CURRENT/public" >&2; exit 2; }
if [[ ! -f "$SHARED/.env" && -L "$CURRENT" && -f "$CURRENT/.env" ]]; then
  cp -p "$CURRENT/.env" "$SHARED/.env"
  chmod 600 "$SHARED/.env"
fi
[[ -f "$SHARED/.env" ]] || { echo "Create and secure $SHARED/.env before deploying." >&2; exit 2; }
[[ "$(stat -c '%a' "$SHARED/.env" 2>/dev/null || stat -f '%Lp' "$SHARED/.env")" == 600 ]] || { echo 'shared/.env must be mode 0600.' >&2; exit 2; }
[[ -f "$BACKUP_PATH/OFFHOST_VERIFIED" && -f "$BACKUP_PATH/SHA256SUMS" ]] || { echo 'A verified off-host backup is required before release activation.' >&2; exit 2; }
(cd "$BACKUP_PATH" && sha256sum --check SHA256SUMS)
[[ -f "$BACKUP_PATH/OFFHOST_VERIFIED" && -f "$RESTORE_DRILL_RECEIPT" ]] || { echo 'Off-host verification or restore-drill evidence is missing.' >&2; exit 2; }
[[ "$(stat -Lc '%a' "$RESTORE_DRILL_RECEIPT" 2>/dev/null || stat -f '%Lp' "$RESTORE_DRILL_RECEIPT")" == 600 ]] || { echo 'Restore-drill receipt must be mode 0600.' >&2; exit 2; }
BACKUP_MANIFEST_HASH="$(cd "$BACKUP_PATH" && sha256sum SHA256SUMS | awk '{print $1}')"
grep -Fxq "backup_manifest_sha256=$BACKUP_MANIFEST_HASH" "$BACKUP_PATH/OFFHOST_VERIFIED" || { echo 'Off-host verification marker does not match this backup manifest.' >&2; exit 2; }
grep -Fxq 'result=passed' "$RESTORE_DRILL_RECEIPT" || { echo 'Restore-drill receipt does not record a successful drill.' >&2; exit 2; }
grep -Fxq "backup_manifest_sha256=$BACKUP_MANIFEST_HASH" "$RESTORE_DRILL_RECEIPT" || { echo 'Restore-drill receipt is for a different backup artifact set.' >&2; exit 2; }

LOCK="$APP_ROOT/.deploy.lock"
mkdir "$LOCK" 2>/dev/null || { echo 'Another deployment appears active (lock exists). Inspect and remove it only after verification.' >&2; exit 2; }
MIGRATION_STARTED=0
MAINTENANCE=0
finish() {
  status=$?
  if [[ "$status" -ne 0 && "$MAINTENANCE" == 1 && "$MIGRATION_STARTED" == 0 && -L "$CURRENT" ]]; then
    old="$(readlink -f "$CURRENT" || true)"
    [[ -f "$old/artisan" ]] && (cd "$old" && "$PHP_BIN" artisan up --no-ansi >/dev/null 2>&1) || true
  fi
  rmdir "$LOCK" 2>/dev/null || true
  exit "$status"
}
trap finish EXIT INT TERM
mkdir -p "$NEW"

if [[ ! -e "$SHARED/storage" ]]; then
  if [[ -L "$CURRENT" && -d "$CURRENT/storage" ]]; then
    cp -aL "$CURRENT/storage" "$SHARED/storage"
  else
    mkdir -p "$SHARED/storage"
  fi
fi
mkdir -p "$SHARED/storage/app/private" "$SHARED/storage/framework/cache/data" "$SHARED/storage/framework/sessions" "$SHARED/storage/framework/views" "$SHARED/storage/logs"
chmod 700 "$SHARED/storage/app/private"
CUSTOM_FONTS_SHARED="$SHARED/custom-fonts"
if [[ ! -d "$CUSTOM_FONTS_SHARED" ]]; then
  mkdir -p "$CUSTOM_FONTS_SHARED"
  if [[ -L "$CURRENT" ]]; then
    OLD_RELEASE="$(readlink -f "$CURRENT")"
    OLD_CUSTOM_FONTS="$OLD_RELEASE/public/fonts/custom"
    if [[ -d "$OLD_CUSTOM_FONTS" && ! -L "$OLD_CUSTOM_FONTS" ]]; then cp -a "$OLD_CUSTOM_FONTS/." "$CUSTOM_FONTS_SHARED/"; fi
  fi
fi
chmod 755 "$CUSTOM_FONTS_SHARED"
# Copy only the built release; keep .env and user data outside versioned releases.
tar -C "$SOURCE" --exclude='./.git' --exclude='./.env' --exclude='./storage' --exclude='./node_modules' --exclude='./tests/e2e/runtime.sqlite' -cf - . | tar -C "$NEW" -xf -
mkdir -p "$NEW/public/fonts"
rm -rf "$NEW/public/fonts/custom"
ln -s "$CUSTOM_FONTS_SHARED" "$NEW/public/fonts/custom"
ln -s "$SHARED/.env" "$NEW/.env"
ln -s "$SHARED/storage" "$NEW/storage"
[[ -f "$NEW/artisan" && -f "$NEW/vendor/autoload.php" && -f "$NEW/public/build/manifest.json" ]] || { echo 'Release must include artisan, production vendor/, and prebuilt public/build assets.' >&2; exit 2; }

# Ensure this server's control panel PHP can execute the candidate, not just the uploader's local PHP.
PUBLIC_DOCROOT="$NEW/public" PHP_BIN="$PHP_BIN" "$NEW/ops/preflight-shared-host.sh"
ln -s "$APP_ROOT/releases" "$APP_ROOT/.symlink-probe-$RELEASE_ID"
mv -Tf "$APP_ROOT/.symlink-probe-$RELEASE_ID" "$APP_ROOT/.symlink-probe-current-$RELEASE_ID"
[[ -L "$APP_ROOT/.symlink-probe-current-$RELEASE_ID" ]] || { echo 'Atomic symlink switching is unavailable on this host.' >&2; exit 2; }
rm -f "$APP_ROOT/.symlink-probe-current-$RELEASE_ID"
APP_URL="$(cd "$NEW" && "$PHP_BIN" -r 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo config("app.url");')"
[[ "$APP_URL" == https://* ]] || { echo 'Resolved candidate APP_URL must use HTTPS.' >&2; exit 2; }
OLD_TARGET=''
if [[ -L "$CURRENT" ]]; then OLD_TARGET="$(readlink -f "$CURRENT")"; fi
if [[ -n "$OLD_TARGET" ]]; then
  (cd "$OLD_TARGET" && "$PHP_BIN" artisan down --retry=60 --no-ansi)
  MAINTENANCE=1
fi

MIGRATION_STARTED=1
(cd "$NEW" && "$PHP_BIN" artisan migrate --force --no-ansi)
(cd "$NEW" && "$PHP_BIN" artisan config:clear --no-ansi && "$PHP_BIN" artisan config:cache --no-ansi && "$PHP_BIN" artisan view:cache --no-ansi)

if [[ -n "$OLD_TARGET" ]]; then
  ln -s "$OLD_TARGET" "$APP_ROOT/.previous-$RELEASE_ID"
  mv -Tf "$APP_ROOT/.previous-$RELEASE_ID" "$PREVIOUS"
fi
ln -s "$NEW" "$APP_ROOT/.current-$RELEASE_ID"
mv -Tf "$APP_ROOT/.current-$RELEASE_ID" "$CURRENT"
MAINTENANCE=1
(cd "$NEW" && "$PHP_BIN" artisan up --no-ansi)
MAINTENANCE=0

healthy=0
for attempt in $(seq 1 30); do
  if curl --fail --silent --show-error --max-time 5 "$APP_URL/up" >/dev/null && curl --fail --silent --show-error --max-time 5 "$APP_URL/ready" >/dev/null; then healthy=1; break; fi
  sleep 2
done
if [[ "$healthy" != 1 ]]; then
  if [[ -n "$OLD_TARGET" && "${CONFIRM_ROLLBACK_SAFE:-}" == 'YES-I-REVIEWED-FORWARD-MIGRATIONS' ]]; then
    (cd "$NEW" && "$PHP_BIN" artisan down --retry=60 --no-ansi)
    ln -s "$OLD_TARGET" "$APP_ROOT/.failed-current-$RELEASE_ID"
    mv -Tf "$APP_ROOT/.failed-current-$RELEASE_ID" "$CURRENT"
    (cd "$OLD_TARGET" && "$PHP_BIN" artisan up --no-ansi)
    if curl --fail --silent --show-error --max-time 10 "$APP_URL/up" >/dev/null && curl --fail --silent --show-error --max-time 10 "$APP_URL/ready" >/dev/null; then
      echo 'Health check failed; code symlink returned to the previous release. Database schema stayed forward-only.' >&2
    else
      (cd "$OLD_TARGET" && "$PHP_BIN" artisan down --retry=60 --no-ansi) || true
      echo 'Previous code was restored but did not pass health checks; site is in maintenance mode.' >&2
    fi
  else
    (cd "$NEW" && "$PHP_BIN" artisan down --retry=60 --no-ansi)
    echo 'Health check failed. Site remains in maintenance mode. Review logs; code rollback is blocked unless forward-migration compatibility was explicitly confirmed.' >&2
  fi
  exit 1
fi
printf 'Shared-host release %s passed migration and HTTPS /up + /ready checks. Database migrations were forward-only; retain both releases and verify queue/scheduler cron and a critical user flow.\n' "$RELEASE_ID"
