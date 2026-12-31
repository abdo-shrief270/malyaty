import { devices, expect, test, type Page } from '@playwright/test'
import * as data from '../fixtures/data'
import { FakeApi, stubApi } from './support'

/** Plays the browser's offer to install, which a real one makes only after half a minute of use. */
async function offerInstall(page: Page): Promise<void> {
  await page.evaluate(() => {
    const state = window as unknown as { prompted: number }
    state.prompted = 0
    window.dispatchEvent(Object.assign(new Event('beforeinstallprompt', { cancelable: true }), { prompt: async () => (state.prompted += 1) }))
  })
}
const prompted = (page: Page) => page.evaluate(() => (window as unknown as { prompted: number }).prompted)

test.describe('the browser', () => {
  test.use({ serviceWorkers: 'allow' })

  for (const [prefix, name, title] of [['', 'ماليّاتي', 'لم نتمكن من فتح التطبيق'], ['/en', 'Malyaty', 'We could not open the app']] as const) {
    test(`can install ${prefix || '/'} and has a page for a start without a connection`, async ({ page, context }) => {
      await page.goto(`${prefix}/`)
      const cdp = await context.newCDPSession(page)
      const manifest = await cdp.send('Page.getAppManifest')
      expect(manifest.errors).toEqual([])
      expect(JSON.parse(manifest.data!)).toMatchObject({ name, start_url: `${prefix}/app`, display: 'standalone' })
      // A test runs in a private window, which is the one thing that may stand in the way.
      const { installabilityErrors } = await cdp.send('Page.getInstallabilityErrors')
      expect(installabilityErrors.map((error) => error.errorId).filter((id) => id !== 'in-incognito')).toEqual([])

      await page.waitForFunction(() => navigator.serviceWorker.controller !== null)
      await context.setOffline(true)
      await page.goto(`${prefix}/support`)
      await expect(page.getByRole('heading')).toHaveText(title)
      expect(await page.evaluate(() => caches.keys())).toEqual([])
      await context.setOffline(false)
      await page.getByRole('link').click()
      await expect(page.getByTestId('support-title')).toBeVisible()
    })
  }
})

test.describe('on an iPhone', () => {
  test.use({ userAgent: devices['iPhone 15'].userAgent, viewport: { width: 390, height: 844 } })

  test('the home page shows the steps, until the notice is closed', async ({ page }) => {
    await stubApi(page)
    await page.goto('/en/app')
    await page.getByTestId('install-now').click()
    await expect(page.getByTestId('install-steps')).toContainText('Add to Home Screen')
    await page.getByTestId('install-steps-close').click()
    await page.getByTestId('install-later').click()
    await expect(page.getByTestId('install-notice')).toHaveCount(0)
    await page.reload()
    await expect(page.getByTestId('page-title')).toBeVisible()
    await expect(page.getByTestId('install-notice')).toHaveCount(0)
    // The menu still has it.
    await page.getByTestId('menu-button').click()
    await page.getByTestId('install-app').click()
    await expect(page.getByTestId('install-steps')).toBeVisible()
  })

  test('the app on the home screen offers nothing, and stays signed in', async ({ page }) => {
    await page.addInitScript(() => Object.defineProperty(navigator, 'standalone', { value: true }))
    await stubApi(page, new FakeApi(null))
    await page.goto('/en/auth/sign-in')
    await expect(page.locator('input[name="remember"]')).toBeChecked()
    await stubApi(page)
    await page.goto('/en/app')
    await expect(page.getByTestId('page-title')).toBeVisible()
    await expect(page.getByTestId('install-notice')).toHaveCount(0)
    await expect(page.getByTestId('install-app')).toHaveCount(0)
  })

  test('a new account confirms its address first', async ({ page }) => {
    await stubApi(page, new FakeApi({ ...data.user, email_verified: false }))
    await page.goto('/en/app')
    await expect(page.getByTestId('email-notice')).toBeVisible()
    await expect(page.getByTestId('install-notice')).toHaveCount(0)
  })
})

test.describe('on Android', () => {
  test.use({ userAgent: devices['Pixel 7'].userAgent, viewport: { width: 412, height: 839 } })

  test('the button opens the question of the browser, and goes away once installed', async ({ page }) => {
    await stubApi(page)
    await page.goto('/app')
    await expect(page.getByTestId('install-notice')).toContainText('اجعله على هاتفك')
    await offerInstall(page)
    await page.getByTestId('install-now').click()
    expect(await prompted(page)).toBe(1)
    await expect(page.getByTestId('install-steps')).toBeHidden()
    await page.evaluate(() => window.dispatchEvent(new Event('appinstalled')))
    await expect(page.getByTestId('install-notice')).toHaveCount(0)
  })
})

test('on a computer it is in the menu, only when the browser offers it', async ({ page }) => {
  await stubApi(page)
  await page.goto('/en/app')
  await expect(page.getByTestId('page-title')).toBeVisible()
  await expect(page.getByTestId('install-app')).toHaveCount(0)
  await offerInstall(page)
  await expect(page.getByTestId('install-notice')).toHaveCount(0)
  await page.getByTestId('install-app').click()
  expect(await prompted(page)).toBe(1)
})
