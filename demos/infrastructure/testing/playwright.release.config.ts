import {defineConfig} from '@playwright/test';
import original from './playwright.config';
// Only the distributed demos are included in this suite.
export default defineConfig({
  ...original,
  testIgnore: ['**/expenses*.spec.ts', '**/playground*.spec.ts'],
});
