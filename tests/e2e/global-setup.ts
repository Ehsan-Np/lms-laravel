import { execFileSync } from 'node:child_process';
import { mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { existsSync } from 'node:fs';
import { homedir, tmpdir } from 'node:os';
import { dirname, resolve } from 'node:path';
import type { FullConfig } from '@playwright/test';

export default function globalSetup(_config: FullConfig) {
  const root = process.cwd();
  const localPhp = resolve(homedir(), '.local/bin/php');
  const php = process.env.PHP_BIN || (existsSync(localPhp) ? localPhp : 'php');
  const database = resolve(tmpdir(), 'schoolyar-playwright-e2e.sqlite');
  const key = 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
  mkdirSync(dirname(database), { recursive: true });
  rmSync(database, { force: true });
  rmSync(`${database}-wal`, { force: true });
  rmSync(`${database}-shm`, { force: true });
  writeFileSync(database, '');
  const env = {
    ...process.env,
    APP_ENV: 'local',
    APP_KEY: key,
    APP_DEBUG: 'true',
    APP_URL: 'http://127.0.0.1:8080',
    APP_TIMEZONE: 'UTC',
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: database,
    CACHE_STORE: 'array',
    SESSION_DRIVER: 'array',
    QUEUE_CONNECTION: 'sync',
    FILESYSTEM_DISK: 'private',
    MAIL_MAILER: 'array',
    SMS_DEFAULT: 'kavenegar',
    ZIBAL_BASE_URL: 'http://127.0.0.1:8099',
  };
  execFileSync(php, ['artisan', 'migrate:fresh', '--force'], { cwd: root, env, stdio: 'inherit' });
  execFileSync(php, ['tests/e2e/seed-browser-journey.php'], { cwd: root, env, stdio: 'inherit' });

  return () => {
    rmSync(database, { force: true });
    rmSync(`${database}-wal`, { force: true });
    rmSync(`${database}-shm`, { force: true });
  };
}
