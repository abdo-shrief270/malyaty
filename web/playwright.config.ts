import { defineConfig, devices } from '@playwright/test'

// Smoke tests against the static build (`pnpm build` first), served by scripts/serve-static.mjs.
// E2E_BASE_URL points the same tests at a deployed site instead.
const baseURL = process.env.E2E_BASE_URL || 'http://127.0.0.1:3100'

export default defineConfig({
  testDir: 'tests/e2e',
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
  use: { baseURL, trace: 'retain-on-failure' },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
  webServer: process.env.E2E_BASE_URL
    ? undefined
    : {
        command: 'pnpm preview --port 3100',
        url: baseURL,
        reuseExistingServer: !process.env.CI,
        timeout: 60_000,
      },
})
