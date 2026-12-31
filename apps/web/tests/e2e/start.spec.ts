import { expect, test } from '@playwright/test'
import { AccountsApi } from '../../layers/accounts/tests/support/accounts-api'
import * as accounts from '../../layers/accounts/tests/fixtures/accounts'
import * as data from '../fixtures/data'
import { stubApi } from './support'

// The form for a workspace: from "who is it for" to a home page with accounts, on a phone and in both languages. The first
// questions of a newcomer are in welcome.spec.ts.
for (const { name, prefix, dir, own } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', own: 'عملي الحر' },
  { name: 'English', prefix: '/en', dir: 'ltr', own: 'My freelance work' },
]) {
  test(`in ${name}: a freelancer starts with their accounts`, async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 })
    const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
    const api = new AccountsApi(accounts.allKeys, [])
    api.workspaces = []
    api.on('POST', '/workspaces', ({ body }) => {
      api.workspaces = [{ ...data.personal, name: String(body?.name), persona: 'freelancer' }]
      return { status: 201, body: { data: api.workspaces[0] } }
    })
    await stubApi(page, api)

    await page.goto(`${prefix}/app/workspaces/new`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    // The arrow keys move between the choices.
    await page.getByTestId('persona-essentials').focus()
    await page.keyboard.press('ArrowDown')
    await expect(page.getByTestId('persona-freelancer')).toBeChecked()
    await expect(page.locator('input[name="name"]')).toHaveValue(own)
    expect(await overflow()).toBe(0)
    await page.getByTestId('submit').click()

    await expect(page).toHaveURL(new RegExp(`${prefix}/app/accounts/start$`))
    await page.locator('input[name="cash-amount"]').fill('١٥٠٠')
    await page.locator('[data-row="foreign"] input[type="checkbox"]').check()
    await page.locator('input[name="foreign-amount"]').fill('500')
    expect(await overflow()).toBe(0)
    await page.getByTestId('submit').click()

    await expect(page).toHaveURL(new RegExp(`${prefix}/app$`))
    await expect(page.locator('[data-widget="account_balances"]')).toBeVisible()
    expect(api.accounts.map(({ type, current_balance }) => [type, current_balance])).toEqual([
      ['cash', { amount: 150_000, currency: 'EGP' }],
      ['bank', { amount: 50_000, currency: 'USD' }],
    ])
  })
}
