# Deployment baseline for provider-neutral shared hosting

This profile targets ordinary Linux shared hosting (Apache/LiteSpeed or equivalent), not a named provider. It is deliberately capability-based: a host that lacks the requirements below must fail preflight rather than receive a weakened deployment. Docker Compose is an optional deployment profile and is not required for this shared-host profile. For a first install on a new, empty DB, use the Persian browser wizard documented in `INSTALLER.md`; it writes `.env` with restrictive permissions and creates the first administrator/school. It is not an upgrade path. Keep `/install` access temporarily restricted until setup finishes.

## Supported baseline

- **PHP:** Laravel 13 framework minimum is PHP 8.3, but the current locked dependency set includes Symfony 8.2 packages requiring PHP **8.4.1+**; this release therefore preflights at PHP 8.4.1+. Lowering the operational minimum requires re-resolving and testing `composer.lock` against PHP 8.3, not just changing the version check. PHP CLI and web/FPM versions must match. Required extensions include `pdo_mysql`, `openssl`, `mbstring`, `ctype`, `curl`, `dom`, `fileinfo`, `filter`, `hash`, `json`, `session`, `tokenizer`, `xml`, `xmlreader`, `xmlwriter`, `simplexml`, `gd`, `zip`, `zlib`, `intl`, and `sodium`. Composer's platform check is run when Composer is available.
- **Database:** use a separately provisioned MySQL database with a least-privilege application account. Laravel lists MySQL 5.7+ as framework-supported, but this application standardizes shared-host production on **MySQL 8.0.32+**. Lower versions are not approved by this project baseline; the CI file defines a separate MariaDB 11.4 integration-test job, which is not proof of a production database check. CI currently defines a MariaDB 11.4 job; it has not been executed in this local environment. The exact production host version still needs to be confirmed before a real migration.
- **Access:** PHP CLI, SSH/terminal or an equivalent controlled command runner, Composer 2 for dependency updates, and cron. If Composer is unavailable on the host, upload a release built elsewhere with `vendor/` and still run `composer check-platform-reqs --no-dev` in CI against the target PHP version.
- **Web root:** configure the domain's document root to this release's `public/` directory only. Never expose the repository root, `.env`, `vendor/`, or private storage under the web root. `public/.htaccess` supplies the Apache/LiteSpeed front controller and baseline response headers; other servers must implement equivalent rules.
- **Secrets and writes:** keep `.env` outside the document root with mode `0600`; use a unique production `APP_KEY`; permit the PHP service user to write only to `storage/` and `bootstrap/cache/`. Private family documents remain in `storage/app/private`, not `public/`.
- **Portable services:** the shared-host profile uses MySQL-backed sessions, cache, and queue by default (`lms_sessions`, `lms_cache`, `lms_cache_locks`, `jobs`, `failed_jobs`). Redis is optional, not a readiness prerequisite unless Redis is explicitly selected for cache, session, or queue.
- **TLS:** enable HTTPS using the host's ACME/Let's Encrypt facility or another standards-compliant certificate manager. Set `APP_URL=https://…`, `APP_DEBUG=false`, and `SESSION_SECURE_COOKIE=true`; verify the public certificate and `/up` and `/ready` endpoints after every release.

## Build and activation outline

1. Build front-end assets away from the production request path (`npm ci && npm run build`). Include `public/build/manifest.json` and the production assets in the release.
2. Install locked PHP dependencies (`composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader`) or upload the equivalent built `vendor/` tree. Never run `composer update` during production deployment.
3. Put each code release outside the web root. Keep `.env` and `storage/` persistent and private. The portable `ops/deploy-shared-host.sh` profile uses `APP_ROOT/current` and atomic symlinks; configure the domain document root exactly as `APP_ROOT/current/public`. It rejects hosts that cannot support the symlink switch instead of silently falling back to an unsafe layout. Example from a built/uploaded release:

```sh
APP_ROOT="$HOME/apps/schoolyar" \
PUBLIC_DOCROOT="$HOME/apps/schoolyar/current/public" \
BACKUP_PATH="$HOME/verified-backups/2026-12-18T120000Z" \
RESTORE_DRILL_RECEIPT="$HOME/restore-evidence/2026-12-18.txt" \
RELEASE_ID="2026-12-18T120500Z" \
bash ops/deploy-shared-host.sh
```

If a release fails after migration, code rollback is allowed only with an explicit review of forward-migration compatibility. Run `ops/rollback-shared-host.sh` with the same APP_ROOT/PUBLIC_DOCROOT and `CONFIRM_FORWARD_ONLY_MIGRATIONS=YES-I-REVIEWED-FORWARD-MIGRATIONS`. It changes application code only and never runs `migrate:rollback`.
4. Before schema changes, run `ops/backup-shared-host.sh` with `BACKUP_DIR`, `BACKUP_REMOTE` (an rclone-configured off-host destination), and `BACKUP_AGE_RECIPIENT`. The script streams the SQL/private-file archives through age encryption, writes checksums, copies via rclone, then compares local and remote artifacts. A local dump alone is not an off-host backup. Perform a restore drill using `ops/restore-shared-host-drill.sh` with a new empty database named `restore_*`, a separate staging release with the same APP_KEY, and a disposable private-storage directory; never point the drill at production.
5. Run `ops/preflight-shared-host.sh` from the release. It checks PHP/runtime requirements, `.env` permissions, public-root isolation, MySQL reachability/version, and write paths; it does not mutate schema. Review the output before running `php artisan migrate --force`.
6. Put the app in maintenance mode, migrate forward, then clear/rebuild config, route, and view caches. Bring it back up and smoke-check `/up`, `/ready`, login, and a representative critical workflow. Do not run `migrate:rollback` as an automatic response to a failed release; use a schema-compatible code rollback or the approved backup recovery plan.

## Cron and queued work

Configure the host's scheduler to run once per minute:

```cron
* * * * * cd /PATH/TO/RELEASE && /PATH/TO/PHP artisan schedule:run >> /dev/null 2>&1
```

For a host without a persistent worker, use its supported cron/background-job facility for the database queue and confirm that it completes within the provider's execution limit. A typical short-run invocation is:

```sh
php artisan queue:work database --stop-when-empty --max-time=50 --tries=5 --timeout=45
```

If the host kills long-running PHP processes or does not support cron, queued notifications and scheduled maintenance are not operational; choose a hosting plan that provides those capabilities rather than silently losing jobs. Monitor `failed_jobs` and alert on queue age/failures.

## Preflight

Run from the application release directory after `.env`, dependencies, and assets are in place:

```sh
chmod 600 .env
PUBLIC_DOCROOT=/actual/domain/document-root bash ops/preflight-shared-host.sh
```

The preflight rejects PHP below 8.4.1 for this locked release, non-MySQL or MySQL below the project baseline, insecure production settings, a document root other than `public/`, missing required extensions, an inaccessible database, or migrations that cannot be read. It intentionally does not migrate production data.

`ops/backup-shared-host.sh` requires `mysqldump`, `age`, `rclone`, and an rclone remote configured with least-privilege credentials. `ops/restore-shared-host-drill.sh` requires a disposable empty `restore_*` MySQL database, a separate staging release with the same APP_KEY, and `RESTORE_DRILL_RECEIPT` pointing outside both app trees. It refuses a non-empty database, verifies archive paths, restores private files only into staging storage, checks the database plus encrypted-document verification command, then writes a mode-0600 receipt bound to the backup-manifest checksum. The deploy script requires that receipt to match the exact backup being deployed. The drill leaves staging data for inspection and never deletes the production source.

## Recovery and deployment boundary

Docker-specific `ops/deploy.sh`, `ops/rollback.sh`, and `ops/restore-drill.sh` are for the optional Compose profile only. Do not run them on shared hosting. Shared-host releases require a separately verified off-host backup and a staging restore using the same application key and compatible PHP/MySQL versions. Keep automatic retention deletion disabled until the organization approves its periods and legal holds. No provider-specific panel, database version, TLS setup, or production deployment is assumed by this repository.
