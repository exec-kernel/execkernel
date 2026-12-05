import { defineConfig } from '@playwright/test';
export default defineConfig({
  testDir: './tests',
  workers: 1,
  fullyParallel: false,
  use: { baseURL: process.env.SHOWCASE_TEST_URL || 'http://127.0.0.1:14330' },
  reporter: 'list'
});
