import { expect, test, type Page } from '@playwright/test'
import * as data from '../../layers/accounts/tests/fixtures/accounts'
import { AccountsApi, company } from '../../layers/accounts/tests/support/accounts-api'
import { stubApi } from './support'

const { ids } = data
const row = (page: Page, id: string) => page.locator(`[data-account-id="${id}"]`)
const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date('2026-12-22T09:00:00Z')))

for (const { name, prefix, dir, nav, on, owed, inUse } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', nav: 'الحسابات', on: 'أكثر من عملة', owed: 'عليك', inUse: 'لا يمكن حذف' },
  { name: 'English', prefix: '/en', dir: 'ltr', nav: 'Accounts', on: 'More than one currency', owed: 'You owe', inUse: 'cannot be deleted' },
]) {
  test(`in ${name}: an account in another currency is added, which switches a feature on, and is archived when it cannot be deleted`, async ({ page }) => {
    const api = await stubApi(page, new AccountsApi())
    await page.goto(`${prefix}/app`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await expect(page.getByTestId('account-balances')).toBeVisible()
    await page.getByTestId('app-nav').getByRole('link', { name: nav }).click()
    await expect(page).toHaveURL(new RegExp(`${prefix}/app/accounts/?$`))
    await expect(row(page, ids.card)).toContainText(owed)

    await page.getByTestId('add-account').click()
    const dialog = page.locator('dialog[open]')
    await dialog.getByTestId('type-bank').check()
    await dialog.locator('input[name="name"]').fill('Travel')
    await dialog.locator('input[name="currency"]').fill('USD')
    await page.keyboard.press('Enter')
    await dialog.locator('input[name="opening_balance"]').fill('250.75')
    await dialog.getByTestId('account-save').click()
    await expect(page.getByTestId('modules-notice')).toContainText(on)
    await expect(page.getByTestId('accounts')).toContainText('250.75')
    await page.getByTestId('modules-undo').click()
    await expect(page.getByTestId('modules-notice')).toHaveCount(0)
    expect(api.calls('PATCH', '/modules/multi_currency')).toHaveLength(1)

    api.used.add(ids.bank)
    await row(page, ids.bank).getByRole('link').click()
    await expect(page.getByTestId('account-balance')).toContainText('18,450.50')
    await page.getByTestId('account-remove').click()
    await dialog.getByTestId('confirm').click()
    await expect(dialog).toContainText(inUse)
    await dialog.getByTestId('confirm').click()
    await expect(page.getByTestId('account-archived')).toBeVisible()
    await page.getByTestId('back').click()
    await expect(row(page, ids.bank)).toHaveCount(0)
    await page.getByTestId('archive-toggle').click()
    await expect(row(page, ids.bank)).toBeVisible()
  })
}

test('the keyboard alone adds an account, and stays near what goes away', async ({ page }) => {
  const api = await stubApi(page, new AccountsApi(data.allKeys, []))
  await page.goto('/en/app/accounts')
  const dialog = page.locator('dialog[open]')
  await page.getByTestId('empty-state').getByRole('button').press('Enter')
  await dialog.getByTestId('type-cash').focus()
  for (const key of ['ArrowRight', 'ArrowRight', 'ArrowRight']) await page.keyboard.press(key)
  await expect(dialog.getByTestId('type-credit_card')).toBeChecked()
  await dialog.locator('input[name="name"]').fill('Blue')

  // Escape does not take what was typed, however often it is pressed.
  const question = page.getByTestId('unsaved')
  await page.keyboard.press('Escape')
  await expect(question.getByTestId('cancel')).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(question).toBeHidden()
  await page.keyboard.press('Escape')
  await expect(question.getByTestId('cancel')).toBeFocused()
  await expect(question.getByTestId('cancel')).toHaveText('Keep writing')
  await question.getByTestId('cancel').press('Enter')
  await expect(dialog.locator('input[name="name"]')).toHaveValue('Blue')
  await expect(dialog.locator('input[name="name"]')).toBeFocused()

  await dialog.locator('input[name="opening_balance"]').fill('300')
  await page.keyboard.press('Enter')
  const added = page.getByTestId('accounts').getByRole('link')
  await expect(added).toBeFocused()
  await expect(added).toHaveAccessibleName(/Blue.*You owe EGP 300/)
  expect(api.calls('POST', '/accounts')[0]?.body).toMatchObject({ type: 'credit_card', opening_balance: { amount: -30_000, currency: 'EGP' } })

  await page.keyboard.press('Enter')
  await expect(page.getByRole('heading', { level: 1, name: 'Blue' })).toBeVisible()
  await page.getByTestId('account-hide').press('Enter')
  await dialog.getByTestId('confirm').press('Enter')
  await expect(page.getByTestId('account-share')).toBeFocused()
  await page.getByTestId('account-archive').press('Enter')
  await dialog.getByTestId('confirm').press('Enter')
  await expect(page.getByTestId('account-restore')).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(page.getByTestId('account-archive')).toBeFocused()
  await page.getByTestId('account-remove').press('Enter')
  await dialog.getByTestId('confirm').press('Enter')
  await expect(page).toHaveURL(/\/en\/app\/accounts\/?$/)
  await expect(page.getByTestId('empty-state').getByRole('button')).toBeFocused()
})

test('a refused form gives the focus back to its button, and typed text is asked about before the page goes', async ({ page }) => {
  const api = await stubApi(page, new AccountsApi())
  api.on('POST', '/accounts', { status: 403, body: { error: { code: 'forbidden', message: 'Your role does not allow this.', details: {} } } })
  await page.goto('/en/app')
  await page.getByTestId('app-nav').getByRole('link', { name: 'Accounts' }).click()
  await page.getByTestId('add-account').click()
  await page.getByTestId('type-bank').check()
  await page.locator('dialog[open] input[name="name"]').fill('Main')
  await page.getByTestId('account-save').click()
  await expect(page.getByTestId('account-form-error')).toBeInViewport()
  await expect(page.getByTestId('account-save')).toBeFocused()
  await page.goBack()
  await page.getByTestId('unsaved').getByTestId('cancel').click()
  await expect(page.locator('dialog[open] input[name="name"]')).toHaveValue('Main')
  await expect(page).toHaveURL(/\/en\/app\/accounts\/?$/)
})

test('nothing of the pages is wider than a phone, whatever the balance', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  const api = company()
  const most = { amount: -Number.MAX_SAFE_INTEGER, currency: 'EGP' }
  api.accounts = [...api.accounts, data.account({ id: ids.unknown, type: 'credit_card', name: 'The card with the longest name of all of them in this company', opening_balance: most, current_balance: most, sort: 30 })]
  api.totals = data.totals({ net: most, debts: most, missing_currencies: ['SDG'] })
  await stubApi(page, api)
  for (const prefix of ['', '/en']) {
    await page.goto(`${prefix}/app`, { waitUntil: 'networkidle' })
    expect(await overflow(page)).toBe(0)
    await page.goto(`${prefix}/app/accounts`, { waitUntil: 'networkidle' })
    await page.getByTestId('archive-toggle').click()
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('add-account').click()
    await page.getByTestId('type-custody').check()
    expect(await page.locator('dialog[open]').evaluate((dialog) => dialog.scrollWidth - dialog.clientWidth)).toBe(0)
    await page.goto(`${prefix}/app/accounts/${ids.unknown}`, { waitUntil: 'networkidle' })
    await expect(page.getByTestId('account-balance')).toContainText('90,071,992,547,409.91')
    expect(await overflow(page)).toBe(0)
  }
})
