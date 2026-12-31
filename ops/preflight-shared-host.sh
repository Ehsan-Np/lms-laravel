#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
PHP_BIN="${PHP_BIN:-php}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
PUBLIC_DOCROOT="${PUBLIC_DOCROOT:-$ROOT/public}"

[[ -f .env ]] || { echo 'Missing production .env.' >&2; exit 2; }
mode="$(stat -Lc '%a' .env 2>/dev/null || stat -f '%Lp' .env)"
[[ "$mode" == 600 ]] || { echo '.env must be chmod 600.' >&2; exit 2; }
[[ -f vendor/autoload.php && -f public/build/manifest.json ]] || { echo 'Upload/install vendor dependencies and build public assets before preflight.' >&2; exit 2; }
[[ -w storage && -w bootstrap/cache && -w storage/app/private ]] || { echo 'The PHP service user needs write access to storage, bootstrap/cache, and storage/app/private.' >&2; exit 2; }
[[ -x "$PHP_BIN" ]] || command -v "$PHP_BIN" >/dev/null || { echo 'PHP CLI is required; select PHP 8.4.1 or newer for this locked release in the hosting control panel.' >&2; exit 127; }

"$PHP_BIN" -r '
$version = PHP_VERSION;
if (version_compare($version, "8.4.1", "<")) { fwrite(STDERR, "This release lock requires PHP 8.4.1+ (Laravel 13 framework minimum is 8.3); found {$version}.\n"); exit(2); }
$required = ["pdo_mysql", "openssl", "mbstring", "ctype", "curl", "dom", "fileinfo", "filter", "hash", "json", "session", "tokenizer", "xml", "xmlreader", "xmlwriter", "simplexml", "gd", "zip", "zlib", "intl", "sodium"];
$missing = array_values(array_filter($required, fn($extension) => ! extension_loaded($extension)));
if ($missing) { fwrite(STDERR, "Missing PHP extensions: ".implode(", ", $missing)."\n"); exit(2); }
echo "PHP ".PHP_VERSION." and required extensions: OK\n";
'

if command -v "$COMPOSER_BIN" >/dev/null 2>&1; then
  "$COMPOSER_BIN" check-platform-reqs --no-dev
else
  echo 'Composer is not on PATH; runtime can use an uploaded vendor/ tree, but dependency updates must be built elsewhere.'
fi

"$PHP_BIN" -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$errors = [];
if (config("app.env") !== "production") $errors[] = "APP_ENV must be production";
if (config("app.debug") !== false) $errors[] = "APP_DEBUG must be false";
if (! str_starts_with((string) config("app.url"), "https://")) $errors[] = "APP_URL must use HTTPS";
$customFonts = public_path("fonts/custom");
if (! is_dir($customFonts) || ! is_writable($customFonts) || ! is_readable($customFonts)) $errors[] = "public/fonts/custom must be readable by the web server and writable by the PHP service user";
if (config("session.secure") !== true) $errors[] = "SESSION_SECURE_COOKIE must be true";
if (config("database.default") !== "mysql") $errors[] = "DB_CONNECTION must be mysql";
if (config("queue.default") !== "database") $errors[] = "QUEUE_CONNECTION must be database on the generic shared-host profile";
if ($errors) { fwrite(STDERR, implode("; ", $errors)."\n"); exit(2); }
$row = $app["db"]->selectOne("select version() as version");
$mysqlVersion = preg_replace("/[^0-9.].*$/", "", (string) $row->version);
if (version_compare($mysqlVersion, "8.0.32", "<")) { fwrite(STDERR, "Project baseline is MySQL 8.0.32+; detected ".$row->version.". Do not deploy until compatibility is reviewed.\n"); exit(2); }
echo "Production configuration and MySQL ".$row->version.": OK\n";
'

"$PHP_BIN" artisan migrate:status --no-ansi >/dev/null
expected="$(realpath "$ROOT/public")"
actual="$(realpath "$PUBLIC_DOCROOT" 2>/dev/null || true)"
[[ -n "$actual" && "$actual" == "$expected" ]] || { echo "Set the domain document root to the application's public/ directory only. Expected: $expected" >&2; exit 2; }
[[ -r public/.htaccess ]] || { echo 'Apache/LiteSpeed public/.htaccess is missing; configure equivalent front-controller and deny rules on the web server.' >&2; exit 2; }
echo 'Shared-host preflight passed. This checks configuration and DB connectivity; it does not apply migrations or alter production data.'
