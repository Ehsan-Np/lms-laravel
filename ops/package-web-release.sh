#!/usr/bin/env bash
set -Eeuo pipefail

SOURCE="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
VERSION="${1:-}"
OUTPUT="${2:-$SOURCE/../schoolyar-lms-release.zip}"
[[ -n "$VERSION" ]] || { echo 'Usage: ops/package-web-release.sh VERSION [OUTPUT.zip]' >&2; exit 2; }
[[ "$VERSION" =~ ^[A-Za-z0-9][A-Za-z0-9._+-]{0,79}$ ]] || { echo 'Invalid release version.' >&2; exit 2; }
command -v python3 >/dev/null || { echo 'Python 3 is required to create the checksummed release archive.' >&2; exit 127; }

# Do not let a local Vite server leak localhost:5173 into the release.
rm -f "$SOURCE/public/hot"
if [[ "${SKIP_ASSET_BUILD:-false}" != "true" ]] && command -v npm >/dev/null && [[ -f "$SOURCE/package-lock.json" ]]; then
  (cd "$SOURCE" && npm ci --no-audit --no-fund && npm run build)
fi
[[ -f "$SOURCE/public/build/manifest.json" ]] || { echo 'Production frontend assets are missing. Run npm ci && npm run build.' >&2; exit 2; }
[[ -f "$SOURCE/vendor/autoload.php" ]] || { echo 'vendor/ is missing. Run composer install before packaging.' >&2; exit 2; }
command -v php >/dev/null || { echo 'PHP CLI is required to generate Laravel package-discovery manifests.' >&2; exit 127; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
RELEASE="$WORK/release"
mkdir -p "$RELEASE"
for path in app bootstrap config database/migrations database/seeders public resources routes vendor; do
  if [[ -d "$SOURCE/$path" ]]; then
    mkdir -p "$RELEASE/$(dirname "$path")"
    cp -a "$SOURCE/$path" "$RELEASE/$(dirname "$path")/"
  fi
done
for file in artisan index.php .htaccess composer.json composer.lock package.json package-lock.json vite.config.js tsconfig.json .env.example START-HERE-FA.txt; do
  [[ -f "$SOURCE/$file" ]] && cp -a "$SOURCE/$file" "$RELEASE/"
done
for file in docs/INSTALLER.md docs/WEB_UPDATER.md docs/PRODUCT_BASELINE.md docs/TIME_FORMAT_AUDIT.md docs/RELEASE_BUILD_AND_RECOVERY.md docs/access-handler-matrix.csv; do
  [[ -f "$SOURCE/$file" ]] && { mkdir -p "$RELEASE/$(dirname "$file")"; cp -a "$SOURCE/$file" "$RELEASE/$file"; }
done
if [[ -f "$SOURCE/ops/xampp-web-runtime-probe.php" ]]; then
  mkdir -p "$RELEASE/ops"
  cp -a "$SOURCE/ops/xampp-web-runtime-probe.php" "$RELEASE/ops/"
fi
if command -v composer >/dev/null; then
  (cd "$RELEASE" && composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader --no-scripts)
else
  echo 'WARNING: Composer is unavailable here; the complete current vendor tree is bundled. Build in CI with Composer for a production-only vendor tree.' >&2
fi
mkdir -p "$RELEASE/bootstrap/cache" "$RELEASE/storage/app/private" "$RELEASE/storage/framework/cache/data" "$RELEASE/storage/framework/sessions" "$RELEASE/storage/framework/views" "$RELEASE/storage/framework/testing" "$RELEASE/storage/logs"
# Package manifests are needed by Laravel package auto-discovery at runtime. Composer scripts are
# disabled above for deterministic builds, so generate these two safe metadata files explicitly.
rm -f "$RELEASE/bootstrap/cache/packages.php" "$RELEASE/bootstrap/cache/services.php"
(cd "$RELEASE" && APP_ENV=production APP_DEBUG=false php artisan package:discover --no-interaction --no-ansi)
for file in packages.php services.php; do
  [[ -s "$RELEASE/bootstrap/cache/$file" ]] || { echo "Laravel package discovery did not create bootstrap/cache/$file" >&2; exit 2; }
  chmod 0644 "$RELEASE/bootstrap/cache/$file"
done
# Strip environment-specific caches, local runtime data, and all generated secrets, but preserve
# the two package-discovery manifests generated for this exact bundled vendor tree.
find "$RELEASE/bootstrap/cache" -maxdepth 1 -type f -name '*.php' ! -name 'packages.php' ! -name 'services.php' -delete 2>/dev/null || true
rm -f "$RELEASE/public/hot" "$RELEASE/.env"
find "$RELEASE/storage" -type f ! -name '.gitkeep' -delete 2>/dev/null || true
find "$RELEASE/public/fonts/custom" -type f ! -name '.gitkeep' -delete 2>/dev/null || true
for dir in bootstrap/cache storage storage/app storage/app/private storage/framework storage/framework/cache storage/framework/cache/data storage/framework/sessions storage/framework/views storage/framework/testing storage/logs; do
  mkdir -p "$RELEASE/$dir"
  touch "$RELEASE/$dir/.gitkeep"
done

python3 - "$RELEASE" "$OUTPUT" "$VERSION" <<'PY'
from pathlib import Path
import hashlib, json, os, sys, zipfile
root=Path(sys.argv[1]); output=Path(sys.argv[2]); version=sys.argv[3]
files={}
for p in sorted(root.rglob('*')):
    if p.is_symlink():
        raise SystemExit(f'Release may not contain symlinks: {p.relative_to(root)}')
    if not p.is_file():
        continue
    rel=p.relative_to(root).as_posix()
    if rel == 'schoolyar-release.json' or rel == '.env' or rel == 'public/hot':
        continue
    if rel.startswith('storage/') and not rel.endswith('/.gitkeep'):
        continue
    if rel.startswith('bootstrap/cache/') and rel not in {'bootstrap/cache/.gitkeep','bootstrap/cache/.gitignore','bootstrap/cache/packages.php','bootstrap/cache/services.php'}:
        continue
    files[rel]=hashlib.sha256(p.read_bytes()).hexdigest()
for required in ['artisan','bootstrap/app.php','bootstrap/cache/packages.php','bootstrap/cache/services.php','composer.json','vendor/autoload.php','public/build/manifest.json','.env.example']:
    if required not in files:
        raise SystemExit(f'Missing required release file: {required}')
epoch=int(os.environ.get('SOURCE_DATE_EPOCH', '315532800'))  # 1980-01-01 ZIP timestamp; deterministic when unset
manifest={'product':'schoolyar-lms','package_format':1,'version':version,'runtime_requirements':{'php':'>=8.4.1 <9.0','extensions':['openssl','mbstring','ctype','curl','dom','fileinfo','filter','hash','json','session','tokenizer','xml','xmlreader','xmlwriter','simplexml','gd','zip','zlib','intl','sodium','pdo_mysql','iconv'],'database':['MySQL >=8.0.32','MariaDB >=11.4.0']},'files':files}
if 'SOURCE_DATE_EPOCH' in os.environ:
    manifest['created_at_utc']=__import__('datetime').datetime.fromtimestamp(epoch,__import__('datetime').timezone.utc).isoformat()
(root/'schoolyar-release.json').write_text(json.dumps(manifest,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
output.parent.mkdir(parents=True,exist_ok=True)
with zipfile.ZipFile(output,'w',compression=zipfile.ZIP_DEFLATED,compresslevel=1,allowZip64=True) as z:
    stamp=__import__('datetime').datetime.fromtimestamp(epoch,__import__('datetime').timezone.utc)
    stamp=(max(1980,stamp.year),stamp.month,stamp.day,stamp.hour,stamp.minute,stamp.second - stamp.second % 2)
    for p in sorted(root.rglob('*')):
        if not p.is_file(): continue
        rel=p.relative_to(root).as_posix()
        info=zipfile.ZipInfo(rel, date_time=stamp)
        info.compress_type=zipfile.ZIP_DEFLATED
        info.external_attr=(p.stat().st_mode & 0xFFFF) << 16
        info.create_system=3
        z.writestr(info,p.read_bytes(),compress_type=zipfile.ZIP_DEFLATED,compresslevel=1)
print(f'Created {output}: {len(files)} checksummed files, {output.stat().st_size:,} bytes, version {version}')
PY

