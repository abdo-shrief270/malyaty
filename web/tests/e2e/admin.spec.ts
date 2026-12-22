import { expect, test } from '@playwright/test'
import * as admin from '../../layers/admin/tests/fixtures/admin'
import { AdminApi, notAdmin, RIGHT_CODE } from '../../layers/admin/tests/support/admin-api'
import { FakeApi, stubApi } from './support'

for (const { name, prefix, dir, noAccess, users } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', noAccess: 'هذه الصفحة غير متاحة لحسابك.', users: 'المستخدمون' },
  { name: 'English', prefix: '/en', dir: 'ltr', noAccess: 'This page is not available for your account.', users: 'Users' },
]) {
  test(`in ${name}: somebody who is not a super-admin is refused`, async ({ page }) => {
    const api = await stubApi(page, notAdmin())
    await page.goto(`${prefix}/admin/users`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await expect(page.getByTestId('admin-forbidden')).toContainText(noAccess)
    await expect(page.getByTestId('admin-nav')).toHaveCount(0)
    expect(api.requests.filter((request) => request.path.startsWith('/admin/')).map((request) => request.path)).toEqual(['/admin/session'])
  })

  test(`in ${name}: an admin browses users, signs in as one and comes back`, async ({ page }) => {
    const api = new AdminApi()
    api.recent = false
    await stubApi(page, api)
    await page.goto(`${prefix}/admin`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await page.getByTestId('admin-nav').getByRole('link', { name: users }).click()
    await expect(page.getByTestId('users').locator('[data-user-id]')).toHaveCount(admin.users.length)
    await page.locator('select[name="suspended"]').selectOption('true')
    await expect(page).toHaveURL(new RegExp(`${prefix}/admin/users/?\\?suspended=true$`))
    await expect(page.getByTestId('users').locator('[data-user-id]')).toHaveCount(1)
    await page.locator('select[name="suspended"]').selectOption('')

    await page.locator('input[name="search"]').fill('sara')
    await expect(page.getByTestId('users').locator('[data-user-id]')).toHaveCount(1)
    await page.locator(`[data-user-id="${admin.ids.sara}"]`).click()
    await expect(page.getByTestId('facts')).toContainText('sara@example.com')

    await page.getByTestId('impersonate').click()
    await page.locator('dialog[open] textarea').fill('Ticket 1482: cannot find an invoice')
    await page.locator('dialog[open] [data-testid="confirm"]').click()
    await page.getByTestId('second-factor-form').locator('input[name="code"]').fill(RIGHT_CODE)
    await page.getByTestId('second-factor-submit').click()

    await expect(page).toHaveURL(new RegExp(`${prefix}/app/?$`))
    await expect(page.getByTestId('impersonation-banner')).toContainText('Sara Nabil')
    expect(api.calls('POST', '/admin/impersonations')).toHaveLength(2)
    await page.getByTestId('impersonation-end').click()
    await expect(page).toHaveURL(new RegExp(`${prefix}/admin/?$`))
    await expect(page.getByTestId('admin-nav')).toBeVisible()
    await expect(page.getByTestId('impersonation-banner')).toHaveCount(0)
  })
}

test('when the super-admin was signed out meanwhile, the end of an impersonation leads to sign-in', async ({ page }) => {
  const api = new AdminApi()
  await stubApi(page, api)
  api.on('DELETE', '/impersonation', () => {
    api.user = null
    api.headers = {}
    return { status: 204, headers: { 'X-Impersonation-Ended': 'signed_out' } }
  })
  await page.goto(`/en/admin/users/${admin.ids.sara}`)
  await page.getByTestId('impersonate').click()
  await page.locator('dialog[open] textarea').fill('Ticket 1482: cannot find an invoice')
  await page.locator('dialog[open] [data-testid="confirm"]').click()
  await page.getByTestId('impersonation-end').click()
  await expect(page).toHaveURL(/\/en\/auth\/sign-in\?redirect=/)
})

test('the app and the site load no code of the panel', async ({ page }) => {
  const scripts: string[] = []
  page.on('response', async (response) => {
    if (response.url().includes('/_nuxt/') && response.url().endsWith('.js')) scripts.push(await response.text())
  })
  await stubApi(page, new FakeApi())
  for (const path of ['/en', '/en/app']) {
    await page.goto(path, { waitUntil: 'networkidle' })
  }
  expect(scripts.length).toBeGreaterThan(0)
  // Paths only the pages and composables of the panel ask for.
  for (const call of ['/admin/session', '/plan-options', '/impersonations']) expect(scripts.filter((script) => script.includes(call))).toHaveLength(0)
})

for (const path of ['', '/users', `/users/${admin.ids.sara}`, '/workspaces', `/workspaces/${admin.ids.shop}`, '/plans', '/plans/new', '/modules', '/audit-log']) {
  test(`nothing of /admin${path} is wider than a phone`, async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 })
    const api = new AdminApi()
    api.adminWorkspaces = [{ ...admin.shop, modules: admin.workspaceModules }, admin.home]
    await stubApi(page, api)
    for (const prefix of ['', '/en']) {
      await page.goto(`${prefix}/admin${path}`, { waitUntil: 'networkidle' })
      await expect(page.getByTestId('page-title')).toBeVisible()
      expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBe(0)
    }
  })
}
