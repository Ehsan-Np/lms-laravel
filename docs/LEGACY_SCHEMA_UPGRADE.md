# Legacy Schoolyar schema upgrade

## Supported source

`create_lms_schema` accepts a blank database or the specific legacy lineage preserved in `tests/Fixtures/LegacyMigrations`. The fixture preserves the legacy schema semantics and uses a short explicit name for one generated index name that exceeds MariaDB's 64-character identifier limit. A non-empty database is adopted only when the three expected migration records and the required legacy tables/columns are present. Unknown or partial schemas are rejected before schema changes are attempted. This is not a generic importer for arbitrary historical Schoolyar installations.

## Before production

1. Take and verify a restorable database backup. Test the procedure against a recent, isolated production clone first.
2. Stop application writes and background workers for the maintenance window.
3. Confirm the database has the three supported legacy migration records and take an inventory of tables, row counts, constraints, and indexes.
4. Deploy the exact release and run `php artisan migrate --force --no-interaction` using the production connection.
5. Validate row counts, representative records, application login, billing, exams, file metadata, and audit review before reopening traffic.

Never point the test fixtures or destructive CI commands at a production database. The project does not automatically back up production data.

## Data behavior to review

- Existing rows in the recognized legacy tables are retained; additive tables, columns, indexes, and foreign keys are installed.
- Existing audit rows are kept. New audit hash columns remain nullable; no historical chain hashes are invented or backfilled.
- Legacy OTP challenges without a linked `user_id` are expired during adoption so old unbound codes cannot be redeemed.
- Existing payment idempotency is changed from a global key to `(organization_id, payer_id, idempotency_key)`. Review duplicate combinations before a production run; a conflicting duplicate will make the unique-index migration fail and must be resolved deliberately.
- Legacy exam attempts gain a nullable student link for guest attempts.
- The migration records `legacy_upgrade` mode. Baseline and font-migration rollback are intentionally blocked for an adopted legacy database. Restore the verified pre-upgrade backup to reverse the operation; do not use `migrate:rollback` as a production recovery procedure.

## Automated verification

- `tests/Feature/LegacySchemaUpgradeTest.php` exercises the upgrade with SQLite, representative persisted rows, foreign-key checks, idempotent re-entry, guest-attempt insertion, and rollback protection.
- The CI workflow additionally provisions MariaDB 11.4, applies the legacy fixture and checks row preservation before running the MariaDB PHPUnit suite.
- The CI workflow provisions Redis 7 and checks Redis ping, cache, session, and a real queue-worker round trip.

Local verification completed in this workspace:

- SQLite baseline migration and legacy data-preservation checks.
- MariaDB 11.8.9: previous local validation recorded clean migration, legacy fixture migration and upgrade with representative data assertions, additive font migration rollback/re-apply, and a full MariaDB PHPUnit suite (288 tests / 5,269 assertions). That run predates the new install-state migration and is not equivalent to MariaDB 11.4 CI.
- Redis: a previous local connectivity/cache/session/queue smoke passed; the Redis server version was not pinned in the current evidence record, so it is not equivalent to the CI image `redis:7-alpine`.
- Current SQLite PHPUnit suite: 292 tests / 5,316 assertions, including a complete disposable fresh-install wizard run. Current Playwright E2E: 9/9. PHP lint, Pint, TypeScript check, and production asset build also passed.

The committed CI job remains pinned to MariaDB 11.4 and Redis 7; those exact GitHub-hosted service jobs have not been observed running here. Docker Compose deployment and the encrypted Docker/age restore drill remain unexecuted in this workspace. No production database was accessed or changed.
