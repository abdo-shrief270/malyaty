import { expect, test, type Page } from '@playwright/test'
import * as data from '../fixtures/data'
import { FakeApi, nameNavKeys, stubApi } from './support'

async function signIn(page: Page): Promise<void> {
  await page.locator('input[name="email"]').fill('abdo@example.com')
  await page.locator('input[name="password"]').fill('secret-password')
  await page.getByTestId('submit').click()
}

for (const { name, prefix, dir, home, empty } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', home: 'الرئيسية', empty: 'صفحتك الرئيسية فارغة الآن. تمتلئ بالمزايا التي تفعّلها.' },
  { name: 'English', prefix: '/en', dir: 'ltr', home: 'Home', empty: 'Your home is empty for now. It fills up with the features you turn on.' },
]) {
  test(`in ${name}: a guest signs in and lands on the dashboard`, async ({ page }) => {
    const api = await stubApi(page, new FakeApi(null))
    await page.goto(`${prefix}/app`)
    await expect(page).toHaveURL(new RegExp(`${prefix}/auth/sign-in\\?redirect=`))
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await signIn(page)
    await expect(page).toHaveURL(new RegExp(`${prefix}/app/?$`))
    await expect(page.getByTestId('page-title')).toHaveText(home)
    await expect(page.getByTestId('empty-state')).toContainText(empty)
    expect(api.calls('POST', '/auth/login')[0]?.headers).toMatchObject({ 'x-xsrf-token': 'test-token', 'accept-language': prefix ? 'en' : 'ar' })
    expect(api.calls('GET', '/me/capabilities')[0]?.headers['x-workspace-id']).toBe(data.ids.personal)
  })
}

test('the navigation follows the capabilities of the workspace', async ({ page }) => {
  await stubApi(page)
  await page.goto('/en/app')
  await expect(page.getByTestId('current-workspace')).toHaveText('Home')
  await nameNavKeys(page, {
    ar: { fx_home: 'الرئيسية', fx_ledger: 'الدفتر', fx_inbox: 'الوارد', fx_projects: 'المشاريع' },
    en: { fx_home: 'Start', fx_ledger: 'Ledger', fx_inbox: 'Inbox', fx_projects: 'Projects' },
  })
  const nav = page.getByTestId('app-nav')
  await expect(nav.getByRole('link')).toHaveText(['Home'])

  await page.getByTestId('workspace-switcher').click()
  await page.locator(`[data-workspace-id="${data.ids.shop}"]`).click()
  await expect(page.getByTestId('current-workspace')).toHaveText('Al Noor Shop')
  await expect(nav.getByRole('link')).toHaveText(['Start', 'Ledger', 'Inbox'])

  await page.getByTestId('nav-more-toggle').click()
  await nav.getByRole('link', { name: 'Projects' }).click()
  await expect(page).toHaveURL(/\/en\/app\/settings\/features#module-fx_projects$/)

  // The choice survives a reload.
  await page.reload()
  await expect(page.getByTestId('current-workspace')).toHaveText('Al Noor Shop')
})

test('a guest accepts an invitation after signing in', async ({ page }) => {
  const api = await stubApi(page, new FakeApi(null))
  api.workspaces = [data.personal]
  api.on('POST', '/invites/*/accept', () => {
    api.workspaces = [data.personal, data.shop]
    return { body: { data: data.shop } }
  })
  await page.goto('/en/invites/tok-1')
  await expect(page.getByTestId('invite-preview')).toContainText('Sara Nabil invited you')
  await page.getByTestId('invite-sign-in').click()
  await expect(page.locator('input[name="email"]')).toHaveValue('abdo@example.com')
  await signIn(page)
  await page.getByTestId('invite-accept').click()
  await expect(page).toHaveURL(/\/en\/app\/?$/)
  await expect(page.getByTestId('current-workspace')).toHaveText('Al Noor Shop')
})

test('switching language inside the product keeps the page and mirrors it', async ({ page }) => {
  await stubApi(page)
  await page.goto('/en/app/settings/members')
  await page.getByTestId('switch-locale').click()
  await expect(page).toHaveURL(/\/app\/settings\/members$/)
  await expect(page.locator('html')).toHaveAttribute('dir', 'rtl')
  await expect(page.getByTestId('page-title')).toHaveText('الإعدادات')
})

test('a tab that comes back to another user loads again and shows them', async ({ page }) => {
  const api = await stubApi(page)
  await page.goto('/en/app/settings/profile')
  await expect(page.locator('input[name="name"]')).toHaveValue('Abdo Hassan')
  api.user = { ...data.user, id: data.ids.sara, name: 'Sara Nabil' }
  await page.evaluate(() => window.dispatchEvent(new Event('focus')))
  await expect(page.locator('input[name="name"]')).toHaveValue('Sara Nabil')
  await expect(page.getByTestId('user-name')).toHaveText('Sara Nabil')
  expect(api.calls('PATCH', '/me')).toHaveLength(0)
})

test('a session that ended leads to sign-in, says so, and comes back to the page', async ({ page }) => {
  const api = await stubApi(page)
  await page.goto('/en/app/settings/usage')
  await expect(page.getByTestId('usage')).toBeVisible()
  api.user = null
  await page.getByTestId('settings-nav').getByRole('link', { name: 'Devices' }).click()
  await expect(page.getByTestId('sign-in-notice')).toContainText('You were signed out.')
  await signIn(page)
  await expect(page).toHaveURL(/\/en\/app\/settings\/devices\/?$/)
  await expect(page.getByTestId('devices')).toBeVisible()
})

test('on a phone the menu folds and nothing scrolls sideways', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await stubApi(page)
  for (const path of ['/app', '/app/settings/members', '/app/settings/features', '/app/settings/usage', '/en/app/settings/security']) {
    await page.goto(path)
    await expect(page.getByTestId('page-title')).toBeVisible()
    await expect(page.getByTestId('loading')).toHaveCount(0)
    await expect(page.getByTestId('app-nav')).toBeHidden()
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBe(0)
  }
  await page.getByTestId('menu-button').click()
  await expect(page.getByTestId('app-nav')).toBeVisible()
})

test('says so when the API does not answer', async ({ page }) => {
  await page.route(/\/(api\/v1|sanctum)\//, (route) => route.abort())
  await page.goto('/en/app')
  await expect(page.getByTestId('error-title')).toHaveText('We could not open the app')
})
