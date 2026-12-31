# Release-readiness evidence — 2026-12-18

## Current decision and version-label clarification

Package label `madreseyar-v1.0.0` is the requested semantic naming format; **it is not a claim of production approval or acceptance of every product workflow**. Production readiness remains **not approved**: hosted CI for exact MariaDB 11.4 / Redis 7 and the encrypted production-format backup/restore drill have not been run in this workspace. No production database or production service was accessed or changed.

The evidence and older counts below are a dated checkpoint; use `docs/QA_HANDOFF.md` for the latest workspace test and package evidence. The new label does not retroactively validate those earlier environments.

## Evidence completed in the workspace

- Browser installer: Persian three-step `/install` flow added for fresh empty databases: prerequisite checks; DB connection/version/emptiness check; and first system-admin/school creation. It writes `.env` atomically with mode `0600` on direct PHP hosts, or reads existing Compose secret-managed settings without asking for secrets; password values are not kept in sessions or echoed. It uses a double-submit CSRF cookie, per-IP throttling, a durable DB install-state row plus lock, and rejects non-empty databases. Full Docker/hosting first-run was not performed.
- Installer/install-routing feature tests: **7 tests / 66 assertions passed**, covering full SQLite install, installed lock, CSRF retry/token continuity, pages before APP_KEY/session exist, environment-managed secrets without `.env` writes, special-character `.env` values, non-empty DB refusal, and automatic redirects from uninstalled site routes.
- Playwright: **9/9 E2E tests passed** (one worker; 3.5 minutes), after the automatic uninstalled-site redirect change. The formerly hanging registration-approval journey remains green. The E2E web server sets `PHP_CLI_SERVER_WORKERS=4`; dashboard stats are staggered and the readiness helper waits for the quick link. These changes mitigate the observed contention but do not prove a single root cause.
- Front-end: `npm run typecheck` passed and `npm run build` passed.
- PHPUnit on SQLite: **295 tests, 5,335 assertions passed**.
- PHP formatting: Pint fixed one new import-order finding after the installer redirect change; subsequent `pint --test` passed on **293 files**. The local PHP bundle does not load Phar by default, so Pint was run with its Phar extension explicitly enabled.
- PHP syntax validation across **293** PHP files in application/bootstrap/config/database/routes/tests passed; `bash -n` passed for every `ops/*.sh` script.
- MariaDB: previous workspace validation recorded a full **288-test / 5,269-assertion** run on MariaDB **11.8.9**, plus successful empty-schema migration, legacy-data upgrade assertions, and rollback/re-apply. That run predates the new installer-state migration; the new three-migration installer path has only been exercised on SQLite. This is useful compatibility evidence, but is **not** the configured CI version 11.4.
- Redis: previous workspace validation recorded a real Redis connectivity/cache/session/queue smoke, with a worker processing and verifying the job. The Redis server version was not recorded, so this does **not** verify the CI image `redis:7-alpine`.
- Safe local upgrade/restore exercise: created a disposable SQLite legacy schema with synthetic fixture rows, applied the current migrations and legacy assertions, made a SQLite online-backup copy, restored it into a separate temporary clone, then verified migration status, representative historical data, the legacy-upgrade marker, and `PRAGMA foreign_key_check`. Temporary clone and fixtures were removed after the drill. This exercises upgrade/data-preservation and basic database backup/restore semantics only; it does **not** test the encrypted production backup scripts, MariaDB restore, uploads, or production configuration.

## CI and restore gates still open

1. Run the repository's GitHub Actions workflow and retain successful job URLs/logs for `mariadb-114`, `redis-7`, and `static-and-sqlite`.
2. The workspace has no Docker executable/daemon and no local MariaDB/Redis listeners, so the exact `mariadb:11.4` and `redis:7-alpine` services could not be provisioned here. An external CI run or a disposable host with those exact images is required; do not treat the 11.8.9/unknown-version local runs as equivalent.
3. Execute `ops/restore-drill.sh` against a newly-created, encrypted synthetic/test backup and a uniquely named isolated Compose project; retain the sanitized receipt/logs and confirm the project volumes were removed. The script requires Docker and `age`, neither backup artifacts nor private key should be copied into this workspace. Verify private uploads and custom fonts as well as the database.
4. Rebuild `/home/user/schoolyar-lms-release-candidate.zip` only after all gates pass; the existing archive predates the latest E2E/config/formatting changes and must not be distributed as the validated candidate.

## Safety boundary

All database fixtures and restore work performed for this evidence were synthetic and disposable. No production access, production mutation, or production backup download was performed. Keep 1.0 approval blocked until the exact-version CI and encrypted restore-drill evidence above exist.
