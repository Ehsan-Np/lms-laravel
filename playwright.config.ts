import { defineConfig } from '@playwright/test';
import { existsSync } from 'node:fs';
import { homedir, tmpdir } from 'node:os';
import { resolve } from 'node:path';

const localPhp = resolve(homedir(), '.local/bin/php');
const php = process.env.PHP_BIN || (existsSync(localPhp) ? localPhp : 'php');
const database = resolve(tmpdir(), 'schoolyar-playwright-e2e.sqlite');
const appKey = 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
const appEnv = {
  APP_ENV: 'local',
  APP_KEY: appKey,
  APP_DEBUG: 'true',
  APP_URL: 'http://127.0.0.1:8080',
  APP_TIMEZONE: 'UTC',
  PHP_CLI_SERVER_WORKERS: '1',
  DB_CONNECTION: 'sqlite',
  DB_DATABASE: database,
  CACHE_STORE: 'array',
  SESSION_DRIVER: 'array',
  QUEUE_CONNECTION: 'sync',
  FILESYSTEM_DISK: 'private',
  MAIL_MAILER: 'array',
  SMS_DEFAULT: 'kavenegar',
  ZIBAL_BASE_URL: 'http://127.0.0.1:8099',
  VITE_APP_NAME: 'Schoolyar E2E',
};

export default defineConfig({
  testDir: './tests/e2e',
  testMatch: '**/*.spec.ts',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  timeout: 180_000,
  expect: { timeout: 15_000 },
  reporter: [['list'], ['html', { outputFolder: 'playwright-report', open: 'never' }]],
  use: {
    baseURL: 'http://127.0.0.1:8080',
    browserName: 'chromium',
    viewport: { width: 1600, height: 1400 },
    headless: true,
    screenshot: 'only-on-failure',
    trace: 'retain-on-failure',
    video: 'retain-on-failure',
  },
  globalSetup: './tests/e2e/global-setup.ts',
  webServer: [
    {
      command: `${php} artisan serve --host=127.0.0.1 --port=8080`,
      url: 'http://127.0.0.1:8080',
      env: appEnv,
      reuseExistingServer: false,
      timeout: 60_000,
    },
    {
      command: 'npm run dev -- --host 127.0.0.1 --port 5173 --strictPort',
      url: 'http://127.0.0.1:5173/@vite/client',
      reuseExistingServer: false,
      timeout: 60_000,
    },
    {
      command: 'node tests/e2e/mock-zibal.mjs',
      url: 'http://127.0.0.1:8099/health',
      reuseExistingServer: false,
      timeout: 15_000,
    },
  ],
});
