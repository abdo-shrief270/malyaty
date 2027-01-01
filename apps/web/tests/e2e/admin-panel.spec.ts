import { expect, test } from '@playwright/test'
import * as admin from '../../layers/admin/tests/fixtures/admin'
import { AdminApi } from '../../layers/admin/tests/support/admin-api'
import { emptyCapabilities, ids } from '../fixtures/data'
import { FakeApi, stubApi } from './support'

for (const { name, prefix, words } of [
  { name: 'Arabic', prefix: '', words: { needs: '3 رسائل جديدة من المستخدمين', most: 'أكثرهم يتوقف قبل أول معاملة', days: 'كان هنا 23 يومًا من آخر 30', used: 'آخر استخدام' } },
  { name: 'English', prefix: '/en', words: { needs: '3 new messages from users', most: 'Most stop before the first transaction', days: 'Here on 23 of the last 30 days', used: 'Last used' } },
]) {
  test(`in ${name}: from the overview to growth, a user and a workspace`, async ({ page }) => {
    const api = new AdminApi()
    api.adminWorkspaces = [{ ...admin.shop, modules: admin.workspaceModules }]
    await stubApi(page, api)
    await page.goto(`${prefix}/admin`)
    await expect(page.getByTestId('attention')).toContainText(words.needs)

    // One digit beside "Messages" sits in a circle.
    const badge = page.locator('[data-nav-key="feedback"] > span', { hasText: /^3$/ })
    await page.evaluate(() => document.fonts.ready)
    const { width, height } = (await badge.boundingBox())!
    expect([Math.round(width), Math.round(height)]).toEqual([22, 22])

    // Time runs from left to right in both languages.
    const bars = page.getByTestId('signups').locator('[data-column]')
    await expect(bars).toHaveCount(30)
    expect((await bars.first().boundingBox())!.x).toBeLessThan((await bars.last().boundingBox())!.x)
    await bars.first().hover()
    await expect(page.getByTestId('chart-mark')).toContainText(': 3')

    await page.getByTestId('see-growth').click()
    await expect(page.getByTestId('steps')).toBeVisible()
    await expect(page.locator('main')).toContainText(words.most)
    await page.getByTestId('range').locator('[data-value="90"]').click()
    await page.getByTestId('account-type').locator('[data-value="freelance"]').click()
    await expect(page).toHaveURL(/growth\/?\?days=90&account_type=freelance$/)
    await expect(bars).toHaveCount(90)

    await page.goto(`${prefix}/admin/users/${admin.ids.sara}`)
    await expect(page.getByTestId('days-used')).toContainText(words.days)
    await page.getByTestId('user-workspaces').getByRole('link').first().click()
    await expect(page.locator('[data-module="budgets"]').getByTestId('last-used')).toContainText(words.used)
  })
}

test('the app tells which modules were opened, and nothing else', async ({ page }) => {
  const api = new FakeApi().on('POST', '/events', { status: 202 })
  api.capabilities[ids.personal] = { ...emptyCapabilities, modules: { accounts: { state: 'enabled' }, reports: { state: 'enabled' } } }
  await stubApi(page, api)
  await page.goto('/en/app/accounts?secret=1', { waitUntil: 'networkidle' })
  await page.evaluate(() => window.dispatchEvent(new Event('pagehide')))
  await expect.poll(() => api.calls('POST', '/events').length).toBe(1)
  expect(api.calls('POST', '/events')[0]!.body).toEqual({ events: [{ name: 'screen.opened', module: 'accounts', workspace_id: ids.personal, occurred_at: expect.any(String) }] })
})

test('growth is no wider than a phone', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await stubApi(page, new AdminApi())
  for (const prefix of ['', '/en']) {
    for (const days of [30, 90]) {
      await page.goto(`${prefix}/admin/growth?days=${days}`, { waitUntil: 'networkidle' })
      await expect(page.getByTestId('retention')).toBeVisible()
      expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBe(0)
      // What only screen readers get takes no room.
      expect(await page.evaluate(() => document.documentElement.scrollHeight - document.querySelector('main')!.getBoundingClientRect().bottom - window.scrollY)).toBeLessThan(2)
    }
  }
})
