import { defineConfig, devices } from '@playwright/test'

// Tests against the static build (`pnpm build` first), served by scripts/serve-static.mjs. The specs stub the API
// (tests/e2e/support.ts), so none is needed.
// E2E_BASE_URL points the same tests at a deployed site instead.
const baseURL = process.env.E2E_BASE_URL || 'http://127.0.0.1:3100'
// E2E_CHROMIUM uses a browser that is already on the machine instead of the one `playwright install` downloads.
const executablePath = process.env.E2E_CHROMIUM || undefined

export default defineConfig({
  testDir: 'tests/e2e',
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
  // A request that passes the service worker would not reach the stubbed API; install.spec.ts turns it on.
  use: { baseURL, trace: 'retain-on-failure', serviceWorkers: 'block' },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'], launchOptions: { executablePath } } }],
  webServer: process.env.E2E_BASE_URL
    ? undefined
    : {
        command: 'pnpm preview --port 3100',
        url: baseURL,
        reuseExistingServer: !process.env.CI,
        timeout: 60_000,
      },
})
