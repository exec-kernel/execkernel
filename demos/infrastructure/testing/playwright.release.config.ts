import {defineConfig} from '@playwright/test';
import original from './playwright.config';
// The two unreleased app demos remain private; their suites are not part of v0.2.0.
export default defineConfig({
  ...original,
  testIgnore: ['**/expenses*.spec.ts', '**/playground*.spec.ts'],
});
