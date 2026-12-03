import { defineConfig, devices } from '@playwright/test';

// Banco differenziale: lo lancia run.sh, una volta per versione del plugin WP Avacy e per negozio.
export default defineConfig({
  testDir: '.',
  testMatch: 'woo-differential.spec.ts',
  timeout: 180_000,
  expect: { timeout: 15_000 },
  fullyParallel: false,
  workers: 1,
  reporter: [['list']],
  use: { ...devices['Desktop Chrome'], baseURL: process.env.DIFF_BASE_URL, trace: 'retain-on-failure' },
});
