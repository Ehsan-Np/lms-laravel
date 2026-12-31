# Web updater (platform admin)

The settings panel includes a protected updater for a running, installed Schoolyar site. Only a signed-in platform administrator can inspect, stage, or apply a release. It accepts either a ZIP upload from the administrator's computer or a direct HTTPS ZIP URL. The application must be installed; this is not the first-install route and must never be used to adopt an arbitrary legacy schema.

## Build a release package

On a trusted build machine, from the project root:

```sh
ops/package-web-release.sh 2026.12.19 /path/to/schoolyar-release.zip
```

The resulting self-contained ZIP contains locked PHP dependencies (`vendor/`), compiled browser assets (`public/build/`), source files and `schoolyar-release.json` with a SHA-256 checksum for every release file. It does not include `.env`, live storage, database dumps, local uploads, logs, the Vite `public/hot` marker or generated framework caches. If Composer is available on the build machine, the script runs `composer install --no-dev`; otherwise it bundles the local `vendor/` tree and prints a warning. Build in CI with Composer for a production-only dependency tree.

The panel deliberately rejects source-only archives: they lack the runtime dependencies/assets required to finish an update without SSH/Composer/Node. Do not manually edit a release after creating the manifest.

## Apply from the panel

1. Take and verify a recoverable backup of the database and private files, stored outside the app host. Keep it until the release has passed smoke checks.
2. Open **Settings → Software update** as platform administrator. Upload the ZIP or enter its direct HTTPS URL.
3. Review the release version, computed archive SHA-256 and file count. For URL downloads, TLS is verified, redirects are rejected, DNS must resolve only to public IPs; the resolved address is pinned for the request to reduce DNS-rebinding risk. `UPDATE_ALLOWED_HOSTS` can restrict the exact hostnames. Never submit a link you do not trust. The displayed SHA-256 binds the staged archive but is not a publisher signature; obtain the package from a trusted release channel.
4. Confirm the backup checkbox and apply. The updater validates the manifest and every file checksum, rejects path traversal/symlinks/secret or runtime-data paths, creates a code backup under `storage/app/updater/backups/`, enters maintenance mode, replaces files, clears framework caches, runs `php artisan migrate --force`, and returns the app online.
5. Check login, `/up`, `/ready`, one representative school workflow, queue and scheduler before deleting or rotating the backup.

The updater never overwrites `.env`, `storage/`, `bootstrap/cache/`, `public/storage` or `public/hot`; it removes a stale Vite hot marker. A code backup is not a database backup. Migrations are forward-only: if a migration fails, the updater attempts to restore prior code files and records an error class, but it does not run `migrate:rollback` or restore production data. Use the verified database/private-file backup and the operator recovery procedure if schema state is uncertain. The panel warns about this before applying.

## Host requirements and restrictions

- The PHP/FPM user must be able to write the app code directories (`app`, `bootstrap/cache`, `config`, `database`, `public`, `resources`, `routes`, and `vendor`) and private updater storage. If the host uses immutable/read-only releases or symlink-based deploys, use the reviewed CLI deployment workflow instead of enabling web writes.
- PHP Zip extension and sufficient `upload_max_filesize`, `post_max_size`, request timeout and free disk space are required. Defaults are a 300 MiB archive, 700 MiB uncompressed and 30,000 files; they can be lowered or raised with `UPDATE_MAX_PACKAGE_BYTES`, `UPDATE_MAX_UNCOMPRESSED_BYTES`, and `UPDATE_MAX_FILES`.
- The built-in URL downloader accepts direct HTTPS URLs without redirects. Set comma-separated exact hostnames in `UPDATE_ALLOWED_HOSTS` to reduce the download surface. Private/reserved IPs, localhost, credentials in the URL, and non-standard ports are denied.
- Keep the web updater limited to a platform administrator and keep a separate verified off-host backup. An administrator who can apply code packages can execute application code; do not grant this role casually.
