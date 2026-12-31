# First-run installer

Schoolyar now provides a Persian, responsive three-step browser installer at `/install` for a **fresh, empty database**. When setup is incomplete, the site root and SPA entry routes automatically redirect to `/install` on both public domains and localhost; after installation, normal application routing resumes. It checks runtime requirements, tests database connectivity, runs migrations, and creates the first platform administrator plus the first school. It is not an upgrader or importer for an existing installation.

## Before opening the installer

- Build/upload the current release with locked Composer dependencies and front-end assets.
- Provision an empty database and a least-privilege database account. Do not use a production database that already contains data.
- Use PHP 8.4.1+ with every extension listed by the installer preflight, including **Sodium**. On XAMPP, Apache's PHP must load Sodium successfully; a CLI `php -m` result is not proof that Apache loaded it. For Windows/XAMPP, use the `php_sodium.dll` bundled with that exact PHP build and verify with `extension_loaded('sodium')` from a temporary web probe. Do not mix extension DLLs between PHP/XAMPP builds.
- Make sure PHP can write `storage/`, `storage/framework/`, `bootstrap/cache/`, and—on shared hosting—the protected `.env` file or project directory while setup is running.
- On first installation, restrict public access to `/install` using a temporary firewall/IP allow-list or web-server basic authentication if possible. The first visitor who completes an uninstalled site can create its system administrator. The installer is CSRF-protected, rate-limited, uses no Laravel session before the database exists, never echoes database/admin passwords, and locks after success; these controls are not a substitute for restricting first-run access.
- Use HTTPS for public domains. HTTP is accepted only for localhost and `.test` development addresses.
- Installer database support is MySQL 8.0.32+ or MariaDB 11.4+. SQLite is displayed only in local/testing mode. Versions are checked before migrations run.

## Docker Compose

The Compose profile already injects application/database/Redis secrets and database settings from environment files. Provision those secrets first, then open the installer:

```sh
cp .env.example .env
# Local development only; production should use an external secret manager.
bash ops/init-local-secrets.sh
docker compose up --build -d
```

Open `http://localhost:8080/install` for a local-only install, or configure the public HTTPS URL and restrict the installer route before exposing a production deployment. In this mode the installer detects environment-provided secrets and tests the configured database; it does not request or rewrite secret-file values. Complete the database check, then create the platform administrator and first school. Confirm the containers are healthy afterwards:

```sh
docker compose ps
docker compose exec app php artisan migrate:status --no-ansi
```

`ops/init-local-secrets.sh` explicitly creates **local development** secrets; do not reuse those secrets in production. Keep the `secrets/` directory out of Git and backups intended for distribution.

## Shared hosting / direct PHP deployment

1. For the easiest deployment, use the self-contained release ZIP produced by `ops/package-web-release.sh VERSION OUTPUT.zip`. It includes `vendor/`, compiled `public/build/` assets and the writable-directory placeholders; it contains no `.env` or live storage. Extract it outside the web root and point the domain document root at that release's `public/` folder only. The source-only handoff ZIP is not directly runnable until Composer dependencies and frontend assets are installed. The release also includes a hardened root `index.php`/`.htaccess` convenience gateway for Apache/XAMPP when extracted below `htdocs` (for example `http://localhost/l/install`); enable `mod_rewrite` and `AllowOverride All`. This subfolder gateway blocks direct access to the repository source and is not a substitute for the production web-root rule.
2. If deploying manually instead, run the locked Composer install and `npm ci && npm run build` before opening the site; keep the `vendor/` and `public/build/` directories. If the domain document root is pointed at the repository root rather than `public/`, Laravel routes—including `/install`—will not run and private source/configuration files may be exposed.
3. Ensure the PHP user can create/write `storage/`, `storage/framework/`, `storage/app/private/`, `storage/logs/`, and `bootstrap/cache/`. The installer attempts to create missing runtime directories but cannot fix parent-directory ownership/permissions.
4. Create an empty MySQL/MariaDB database and a dedicated user with access only to it.
5. Ensure `.env` is writable by the PHP process during installation (the installer creates it from `.env.example` if absent). Before the first installer page is rendered, the app creates a private, stable temporary encryption key under `storage/framework/`; after the database connection is accepted, that same secure key is persisted as `APP_KEY` in `.env` and the temporary key file is removed. It writes the database connection, production debug setting, URL, and database-backed session/cache/queue settings atomically, then sets permissions to `0600`.
6. The default application log is `storage/logs/zarincode-log.log`. It is created on app boot and receives Laravel application errors; if the previous `storage/logs/laravel.log` exists, its contents are moved into the new filename without discarding the entries. Keep `storage/logs/` writable and protected from public access.
7. Visit `https://your-domain.example/install`, enter the database details, then create the platform administrator and first school's name/slug. The database port is prefilled from `DB_URL`/`DB_PORT` and host-provided MySQL variables when present; otherwise the installer checks the active non-default Laravel setting and readable MySQL/MariaDB server configuration (including common XAMPP `my.ini` locations). The detected source is shown beside the field. If the host does not expose its custom port to PHP, the form clearly labels `3306` as an unverified conventional default and leaves it editable; use the exact port from the hosting panel in that case. The database password is discarded after the connection-test request; it is never kept in a Laravel session.
8. After success, confirm `.env` is mode `0600`, remove any temporary firewall/basic-auth exception only after the lock is verified, then run the deployment preflight and configure queue/scheduler/HTTPS as documented in `SHARED_HOSTING.md`.

## Install state and recovery

Success is recorded in the `lms_installations` database table. The installer also writes a filesystem lock where possible; direct `.env` deployments receive `APP_INSTALLED=true`. `/install` redirects away once any durable marker is present. If an installation migration fails, the installer does **not** drop tables or attempt an unsafe automatic reset. Inspect the server log without sharing secrets, then use a newly created empty disposable database and retry, or restore the approved backup. Never point a fresh installation attempt at an existing production schema.

The database settings form refuses non-empty databases. Upgrading a recognized legacy schema must follow `LEGACY_SCHEMA_UPGRADE.md` on an isolated clone; arbitrary schemas are not supported by the installer.
