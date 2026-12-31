#!/usr/bin/env bash
set -euo pipefail

# Install a project-independent, user-local PHP + Composer runtime. No sudo/apt or DB server needed.
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PREFIX="${HOME}/.local/opt/schoolyar-test-runtime"
BIN="${HOME}/.local/bin"
PHP_VERSION='8.4.29'
PHP_RELEASE="php-${PHP_VERSION}-r1"
PHP_ARCHIVE='php-linux-x86_64.zst'
PHP_URL="https://github.com/publicala/php-ci-static/releases/download/${PHP_RELEASE}"
PHP_SHA256='6a635c8f04d83faf2c417b8c7a7bbaeca94857f6dbcbd7addf7b05ceeb53068b'
COMPOSER_VERSION='2.11.4'
COMPOSER_SHA256='564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de'

command -v curl >/dev/null || { echo 'curl is required' >&2; exit 1; }
command -v sha256sum >/dev/null || { echo 'sha256sum is required' >&2; exit 1; }
command -v tar >/dev/null || { echo 'tar is required' >&2; exit 1; }
command -v zstd >/dev/null || { echo 'zstd is required to unpack the pinned PHP runtime' >&2; exit 1; }
mkdir -p "$PREFIX" "$BIN"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

curl -fsSL --retry 3 "$PHP_URL/SHA256SUMS" -o "$TMP/SHA256SUMS"
curl -fsSL --retry 3 "$PHP_URL/$PHP_ARCHIVE" -o "$TMP/$PHP_ARCHIVE"
(cd "$TMP" && grep " ${PHP_ARCHIVE}$" SHA256SUMS | sha256sum -c -)
zstd -d -f "$TMP/$PHP_ARCHIVE" -o "$TMP/php"
chmod 0755 "$TMP/php"
mkdir "$TMP/php-install"
mv "$TMP/php" "$TMP/php-install/php"
"$TMP/php-install/php" -r 'foreach (["pdo_sqlite","pdo_mysql","sqlite3","sodium","mbstring","xml","xmlreader","xmlwriter","zip","curl","gd","intl","openssl"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "Missing PHP extension: $e\n"); exit(1); } }'
rm -rf "$PREFIX/php"
mv "$TMP/php-install" "$PREFIX/php"

curl -fsSL --retry 3 "https://getcomposer.org/download/${COMPOSER_VERSION}/composer.phar" -o "$TMP/composer.phar"
printf '%s  %s\n' "$COMPOSER_SHA256" "$TMP/composer.phar" | sha256sum -c -
install -m 0644 "$TMP/composer.phar" "$PREFIX/composer.phar"
cat > "$BIN/php.new.$$" <<'WRAPPER'
#!/usr/bin/env sh
exec "$HOME/.local/opt/schoolyar-test-runtime/php/php" "$@"
WRAPPER
cat > "$BIN/composer.new.$$" <<'WRAPPER'
#!/usr/bin/env sh
exec "$HOME/.local/opt/schoolyar-test-runtime/php/php" "$HOME/.local/opt/schoolyar-test-runtime/composer.phar" "$@"
WRAPPER
chmod 0755 "$BIN/php.new.$$" "$BIN/composer.new.$$"
mv -f "$BIN/php.new.$$" "$BIN/php"
mv -f "$BIN/composer.new.$$" "$BIN/composer"

printf '\nInstalled local tools:\n'
"$BIN/php" -v
"$BIN/composer" --version --no-ansi
printf '\nVerified required extensions:\n'
"$BIN/php" -r 'echo implode(" ", array_filter(["pdo_sqlite","pdo_mysql","sqlite3","sodium","mbstring","xml","xmlreader","xmlwriter","zip","curl","gd","intl","openssl"], "extension_loaded")), "\n";'
printf '\nNo system packages, sudo access, or persistent database server were used.\n'
printf 'Workspace root: %s\n' "$ROOT"
printf 'Add %s to PATH to use php/composer in new shells.\n' "$BIN"
