# Implementation plan — Schoolyar LMS

## Current continuation status — 18 December 2026

- Current local evidence and limitations are recorded in `docs/QA_HANDOFF.md`; latest full run after the formatting repair is 287 PHPUnit tests / 5,251 assertions and 9/9 Playwright E2E scenarios. Global Pint now passes on 274 files, typecheck/build and PHP lint pass, and CI now runs Pint plus direct PHPUnit output. Do not substitute older checkpoint counts later in this plan.
- A requirement-level open-item register with acceptance criteria is now `docs/REQUIREMENTS_TRACEABILITY.md`. It distinguishes code, decisions, and staging-only release evidence; no overall completion percentage is claimed.
- The migration directory currently contains two files, not numbered migrations through 018: a consolidated baseline that deliberately rejects non-empty schemas and the system-font tables migration. No supported upgrade path from an existing historical schema is established. Obtain a real source-release schema/history before authoring an upgrade; do not run a baseline against a populated DB.
- Next bounded work: select one remaining authorization slice from Phase 2 and map endpoint × role × tenant × operation to tests. Add regressions only for confirmed defects. MariaDB/Redis, provider, upgrade, backup/restore rehearsal remain isolated staging work and must not touch production.

## Repository structure

The complete tracked-source/workspace file tree, excluding generated dependencies and build/cache output, is recorded in `PROJECT_STRUCTURE.txt` (generated from the current `/home/user/lms-laravel` tree).

Top-level layout:

```text
lms-laravel/
├── app/                         # Laravel controllers, middleware, models, jobs, services
│   ├── Console/Commands/
│   ├── Enums/
│   ├── Http/Controllers/Api/
│   ├── Http/Middleware/
│   ├── Jobs/
│   ├── Models/
│   └── Services/{Billing,Notifications/{Bots,Sms}}/
├── bootstrap/                   # Laravel bootstrap and provider registration
├── config/                      # app, auth, DB, queue, LMS/provider configuration
├── database/
│   ├── migrations/              # consolidated fresh-install baseline + font tables; legacy upgrade path unverified
│   └── seeders/
├── docker/                      # nginx configuration
├── resources/
│   ├── js/                      # React/TypeScript UI
│   ├── templates/               # import templates
│   └── views/                   # Laravel blade shell
├── routes/                      # API, web, scheduler/console routes
├── tests/
│   ├── Feature/                 # endpoint, tenancy, authorization, workflow tests
│   └── Unit/
├── Dockerfile, Dockerfile.nginx, docker-compose.yml
├── composer.json, composer.lock
├── package.json, package-lock.json
├── IMPLEMENTATION_AUDIT.md
└── PROGRESS_STATUS.md
```

## Phases

1. **Permission catalog and role matrix (started now):** audit every catalog key against actual authorization use; remove inert/ambiguous grants; test positive and negative access for high-risk permission routes; make permission management UI match backend grant rules.
2. **Tenant/query-scope and public callback audit:** review every API handler's tenant ownership query, add cross-tenant negative tests, and verify unauthenticated payment callbacks and bot webhooks are scoped by cryptographic/provider-bound identifiers.
3. **Identity, shared phone and OTP:** verify shared-identity selection, challenge binding, rate limits, phone changes, session invalidation, route accessibility, and SMS adapter contracts; add browser-level flows where the environment supports a browser runner.
4. **Sensitive dossier controls:** test encryption, ordinary-payload non-disclosure, authorized review/audit and access revocation. Document and implement configurable retention only after an explicit policy/retention period is approved; no legal period will be invented.
5. **Classroom/conversation upgrade and privacy:** migration backfill, rollback and cross-section isolation tests, roster/teacher-reassignment behavior, private attachment access, and browser workflow checks. Realtime is a separate feature requiring a product/operations decision.
6. **Release verification:** run database/provider/browser tests in authorized staging, validate backup/restore and deployment configuration, then publish a measured completion report. Passing local tests alone will not be treated as production readiness.

## Phase 1 — targeted coverage implemented; exhaustive review still open

- Checked every permission literal in `PermissionCatalog` against controller use and membership defaults.
- Found five catalog entries that were persisted as built-in role flags but never consulted by authorization handlers: `exam.take`, `finance.view`, `invoice.pay`, `learning.view`, and `student.view`. Current access for those workflows is relation/role-based; exposing them as grantable permissions misleadingly implies they affect endpoint authorization.
- Removed those five inert entries from the grantable catalog and removed their issuance from guardian/student membership defaults. Existing family/record/role checks remain the authorization source of truth.
- Added negative API tests to reject reintroducing these keys as custom grants.
- Added a regression contract test that scans API controllers and fails if a catalog key lacks a permission read/enforcement reference, if a controller reads an undeclared permission key, if a label is missing, or if an admin-only permission falls out of the catalog.
- Added runtime positive/negative authorization coverage across all 21 catalog keys, including role/permission separation for finance, notes, reminders, attachments, reports, exams, courses, registration review, audit, conversation management, sensitive profiles, and password reset. The file-by-file map is `PERMISSION_TEST_MATRIX.md`.
- Historical checkpoint (superseded): before later Phase 2 additions, the suite had **137 tests / 1570 assertions**, then **141 / 1593**. Latest complete PHP validation recorded in the workspace is **176 tests / 1861 assertions**, with lint on **181 files**. During the 18 Dec 2026 documentation review, frontend typecheck and build were re-run successfully; the short `php` name was not on PATH, but the versioned PHP 8.4 executable was invoked directly and the suite/lint ran successfully. See `PROGRESS_STATUS.md` for exact evidence and limits.
- Phase 1's targeted coverage is implemented. Exhaustive endpoint × role × tenant × operation testing remains open; do not treat the targeted map as complete authorization proof.

## Phase 2 — underway

- Added cross-tenant negative coverage to assignment submissions: a student who has valid memberships in both organizations cannot submit against an assignment owned by the other tenant; no submission is created.
- Extended private course attachment coverage so an enrolled student in the wrong organization receives 404 for a foreign tenant's attachment, while the same learner can fetch it in the owning organization.
- Added public payment callback isolation coverage: verification must use the integration credentials from the payment's owning tenant, and settling that payment must not alter another tenant's invoice or payment.
- Bot webhook link completion now locks/revalidates the account and requires an active membership in the token's selected organization (unless platform admin) before consuming a one-time link token or creating the connection. Expired and foreign-only memberships are regression-tested. Exam publication/submission notifications now traverse only an approved family in the exam tenant, and due-reminder processing re-fetches the reminder with its organization scope and eager-loads only a same-tenant approved family. The student conversation peer picker now requires the enrollment row itself to carry the selected organization, not just the matching classroom/student IDs.
- Added cross-tenant family controls: a guardian holding active memberships in two organizations cannot list or mutate documents/profile-change requests for the other tenant's family; a second-tenant school manager cannot download/review the foreign family document or see it in their queue. Parent and reviewer registration views/writes now scope related students/documents by organization, including lock-time resubmission and rejection; regressions prove a mislinked foreign student cannot be read or have status/health data altered.
- Classroom roster rendering/synchronization now verifies that enrollment students and classrooms belong to the selected tenant. Standard student profiles scope enrollment relations, and sensitive dossier guardian flags require a family in the same tenant. Assignment counts, submission listings, grading, and attachment metadata now scope student/file relations to the course tenant. Message-report queues and lock-time review now verify the report's conversation and message belong to the selected tenant. Family document/appeal/change-request queues and review mutations now verify the linked family and associated student also belong to the selected organization. Payment reconciliation, public callback settlement, and invoice payment-history reads now verify payment → invoice → student tenant consistency; checkout ignores cross-tenant payment rows linked to a local invoice. Message deletion no longer mutates a foreign-tenant attachment with a malformed conversation link. Exam grading/finalization now reject attempts linked to a foreign-tenant student, exam-answer reads and grade totals ignore answers linked to another exam, and grade notifications only traverse a same-tenant student/family; the expiry command skips malformed student links. Family registration summaries and communication-report counts also constrain related appeals, change requests, documents, and message reports to the tenant.
- Added cross-tenant exam controls: a teacher with membership in both tenants cannot read an exam or grade an attempt owned by the other tenant; attempt/answer state remains unchanged. Student navigation, answer save, submit, expiry finalization, and the scheduled auto-submit path also scope attempts through the exam's selected organization. Exam results now omit malformed foreign-student attempts and answers even when their parent exam is in the selected tenant.
- Added dossier protection for cross-tenant staff: even with sensitive read/review grants in the selected organization, foreign students' health data returns 404 and no read/review audit event is emitted.
- Added cross-tenant credential/registration mutation tests: tenant admins cannot reset foreign users' or students' passwords, and school managers cannot approve registrations belonging to another tenant.
- Added report isolation for managers belonging to multiple organizations, plus negative tests proving foreign invoice checkout and payment reconciliation do not resolve or mutate records. Invoice/payment reads, status, checkout, and finance reports now also reject invoices linked to a student in a different tenant; the regression verifies no foreign student or invoice data is returned and no payment state changes. Learning and exam reports now also exclude malformed cross-tenant course enrollments/progress and exam attempts whose student belongs to another organization; registration-report relation counts are tenant-scoped for student/document rows. Regression tests exercise these foreign links.
- Expanded cross-tenant conversation tests across read, send, add/remove members, lock, edit, delete, and report; foreign requests return 404 and source message/conversation state is unchanged.
- Added assignment-submission attachment isolation; an attachment bound to a submission in tenant A returns 404 when requested under tenant B.
- Tightened transactional re-fetches to retain organization scope when locking conversations, reported messages, assignment/course relationships, exams, payments, and settlement invoices. The initial lookup was scoped already; the lock-time query now carries the same tenant boundary to avoid relying on a prior read if records change concurrently. Conversation lock changes recheck manager authority after locking, and adding members rechecks actor authority plus target-account tenant eligibility inside the transaction.
- Course analytics now excludes enrollments/progress for students from another organization, course detail hides their attachment metadata, and revision capture/restore handles only attachments belonging to the course tenant. CourseController mutations re-fetch/lock the course with its organization scope, and active-enrollment deletion checks ignore invalid foreign-tenant links.
- Assignment grading now performs a tenant-scoped submission/course/assignment re-fetch under transaction locks, validates the score against the locked assignment points, and commits grade plus audit only after those checks.
- Existing tests also cover tenant-scoped payment status/listing, conversation messages/reports, student/invoice IDs, bot webhook tenant secret binding, and foreign course/resource IDs.
- Latest full PHP validation: PHPUnit **176 tests / 1861 assertions**, lint **181 PHP files**. Frontend `npm run typecheck` and `npm run build` were re-run successfully on 18 Dec 2026. PHP was invoked by its versioned executable path in this review; the result is freshly reproduced. Continue the endpoint/relationship audit for remaining attachment, payment, and family/exam paths; only change a query when the tenant boundary is actually missing, then add a negative regression. Local tests do not certify production callback/provider setup.


## Current status and release gate (18 December 2026)

- Overall product completion remains **N/A** until a weighted requirements backlog and acceptance criteria define a defensible denominator. The targeted 7/7 tenant-audit workstreams are a closed bounded list only; they do not close Phase 2.
- Phase 1 targeted permission checks are implemented; exhaustive route × role × tenant × operation proof remains open. Phase 2 tenant/query-scope review remains underway.
- Latest full PHP suite is 176 tests / 1861 assertions and lint 181 PHP files; middleware inventory is 151 API routes / 462 assertions. Frontend typecheck/build also passed; PHP 8.4.29 was invoked via its versioned executable path.
- Release gates still open: handler-by-handler scope review; MariaDB/Redis and upgrade/rollback rehearsal; browser E2E; provider sandbox/real callback testing; security, backup/restore, monitoring and deployment rehearsal.
- Older checkpoint numbers in the phase notes are retained as history; the latest evidence is `PROGRESS_STATUS.md` and the current-status header in `IMPLEMENTATION_AUDIT.md`.

- New bounded increment: platform organization management now includes minimal-data user search, initial-admin selection, organization status/domain editing, and nine Feature tests / 49 assertions; see the latest audit addendum.
