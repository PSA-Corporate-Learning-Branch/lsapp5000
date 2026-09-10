import { defineConfig } from '@playwright/test';

// Isolated local checks: no ELM, LSApp or LearningHub network traffic.
export default defineConfig({
  testDir: './checks',
  outputDir: './check-results',
  reporter: 'list',
  workers: 1,
  use: { browserName: 'chromium' },
});
