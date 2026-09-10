import { defineConfig, devices } from '@playwright/test';
import { config as loadEnv } from 'dotenv';
import { resolve } from 'node:path';

loadEnv({ path: resolve(__dirname, '.env') });

export default defineConfig({
  testDir: './tests',
  testMatch: '*.spec.ts',
  timeout: 240000,
  fullyParallel: false,
  forbidOnly: !!process.env.CI,
  // Never retry a complete import or the live LearningHub action.
  retries: 0,
  workers: 1,
  reporter: 'html',
  use: {
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    acceptDownloads: true,
    ignoreHTTPSErrors: true,
    httpCredentials: process.env.ELM_SYNC_MODE === 'import' ? {
      username: process.env.IDIR_USER || '', password: process.env.IDIR_PASS || '',
      origin: new URL(process.env.LSAPP_BASE_URL || 'https://gww.bcpublicservice.gov.bc.ca/lsapp/').origin,
    } : undefined,
    launchOptions: { slowMo: 100 },
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
