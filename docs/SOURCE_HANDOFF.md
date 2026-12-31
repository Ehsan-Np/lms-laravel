# Source handoff package

This directory is a source handoff from the current Arena workspace, not a release candidate and not a Git commit. The workspace has no Git metadata, and no GitHub connection is available in this session, so no push or GitHub Actions run is claimed. The current transfer archive is `/home/user/schoolyar-lms-source-handoff.zip`; it passed ZIP integrity and path/content audits. File count and SHA-256 are recorded with the handoff summary.

The handoff ZIP intentionally excludes `.git`, `.env` files other than `.env.example`, dependency directories (`vendor`, `node_modules`), build output, Playwright reports/traces, PHPUnit caches, runtime databases, logs, private uploads, backup artifacts, secret directories, and custom uploaded fonts. Dependency lockfiles, source code, tests, CI workflow, Docker/deployment files, and documentation—including the Persian `/install` first-run wizard and `WHITE_LABEL_DEMO_AUDIT.md`—are included. The wizard was feature-tested and the full SQLite/Playwright suites passed in the workspace; Docker Compose installation and exact-version hosted CI remain external gates.

## Import to a local Git checkout

1. Make a fresh local clone/branch and keep your existing `.env`, secrets, and private files out of the handoff.
2. Extract the ZIP into a temporary directory and compare it with the clone before copying. Overlay only reviewed source files; do not replace `.git`, `.env`, secrets, runtime uploads, or local environment data.
3. Review `git status --short` and `git diff --check`; inspect the complete diff and ensure it contains no credentials or user data.
4. Commit the reviewed changes to a working branch and push it from your own machine.
5. In GitHub Actions, run the `CI` workflow against that exact branch/commit. The GitHub workflow is configured for MariaDB `11.4` and Redis `7-alpine`; this handoff does not claim those jobs have run.

## Remaining release gates

Use `RELEASE_READINESS_2026-12-18.md` for the recorded local evidence and limitations. Exact-version GitHub Actions jobs and the encrypted Docker/age restore drill on a disposable test clone remain external gates. Do not put production secrets or backups in this package or send them to the assistant.
