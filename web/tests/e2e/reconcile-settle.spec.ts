import { expect, test, type Page } from '@playwright/test'
import * as accountData from '../../layers/accounts/tests/fixtures/accounts'
import * as data from '../../layers/contacts/tests/fixtures/contacts'
import { SettleApi } from '../../layers/contacts/tests/support/settle-api'
import { ids as txn } from '../../layers/transactions/tests/fixtures/transactions'
import { stubApi } from './support'

const { ids } = data
const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${data.today}T09:00:00Z`)))

for (const { name, prefix, dir, paid, left, check, same } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', paid: 'دفع لك', left: 'الباقي', check: 'طابق الرصيد', same: 'مطابق' },
  { name: 'English', prefix: '/en', dir: 'ltr', paid: 'They paid you', left: 'Left', check: 'Check the balance', same: 'matches' },
]) {
  test(`in ${name}: a part is paid from the list, a transaction pays the rest, and one payment is taken off`, async ({ page }) => {
    const api = new SettleApi()
    await stubApi(page, api)
    await page.goto(`${prefix}/app/dues`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    // The button lies above the link of the row.
    await page.locator(`[data-due-id="${ids.dinner}"]`).getByTestId('row-pay').click()
    await expect(page.getByRole('heading', { level: 1, name: paid })).toBeVisible()
    await expect(page.locator('input[name="amount"]')).toHaveValue('450.50')
    await page.locator('input[name="amount"]').fill('١٠٠')
    await expect(page.getByTestId('stays')).toContainText('350.50')
    await page.getByTestId('payment-save').click()
    await expect(page.getByTestId('due-left')).toContainText(left)
    await expect(page.getByTestId('due-left')).toContainText('350.50')

    await page.getByTestId('due-pay').click()
    await page.getByTestId('mode-recorded').click()
    await page.locator(`[data-choice="${txn.salary}"]`).click()
    await page.getByTestId('payment-save').click()
    await expect(page.locator('[data-payment-id]')).toHaveCount(2)
    await expect(page.getByTestId('due-pay')).toHaveCount(0)
    expect(api.calls('POST', `/dues/${ids.dinner}/settle`).map(({ body }) => body?.transaction_id)).toEqual([undefined, txn.salary])

    await page.getByTestId('payment-remove').first().click()
    await page.locator('dialog[open]').getByTestId('confirm').click()
    await expect(page.locator('[data-payment-id]')).toHaveCount(1)
    await expect(page.getByTestId('due-left')).toContainText('100')
  })

  test(`in ${name}: the balance of an account is checked`, async ({ page }) => {
    const api = new SettleApi()
    await stubApi(page, api)
    await page.goto(`${prefix}/app/accounts/${accountData.ids.cash}`)
    await page.getByRole('link', { name: check }).click()
    await expect(page.locator('input[name="statement_balance"]')).toBeFocused()
    await page.locator('input[name="statement_balance"]').fill('850')
    await expect(page.getByTestId('difference')).toContainText(same)
    await page.locator('input[name="statement_balance"]').fill('٨٠٠')
    await expect(page.getByTestId('difference')).toContainText('50')
    await page.getByTestId('check-save').click()
    await expect(page.getByTestId('account-checks')).toContainText('50')
    expect(api.calls('POST', `/accounts/${accountData.ids.cash}/reconcile`)).toHaveLength(1)
  })
}

test('a payment is recorded with the keyboard alone', async ({ page }) => {
  const api = new SettleApi()
  await stubApi(page, api)
  await page.goto(`/en/app/dues/${ids.kitchen}/pay`)
  await page.locator('input[name="amount"]').focus()
  await page.keyboard.press('ControlOrMeta+a')
  await page.keyboard.type('5000')
  await page.keyboard.press('Enter')
  await expect(page.getByTestId('due-left')).toContainText('2,500')
  expect(api.calls('POST', `/dues/${ids.kitchen}/settle`)).toHaveLength(1)
})

test('searching the transactions with Enter does not send the form', async ({ page }) => {
  const api = new SettleApi()
  await stubApi(page, api)
  await page.goto(`/en/app/dues/${ids.paper}/pay`)
  await page.getByTestId('mode-recorded').click()
  await page.locator('input[name="transaction_search"]').fill('lunch')
  await page.keyboard.press('Enter')
  await expect(page.locator('[data-choice]')).toHaveCount(1)
  await expect(page.getByTestId('choice-error')).toHaveCount(0)
  await page.locator('[data-choice]').press('Enter')
  await expect(page.getByTestId('choose-another')).toBeFocused()
  expect(api.calls('POST', `/dues/${ids.paper}/settle`)).toHaveLength(0)
})

test('nothing runs over the edge of a phone, also with the largest amounts', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  const api = new SettleApi()
  api.contactsApi.dues = [data.due(ids.dinner, ids.ahmed, 'All of it', { amount: data.egp(999_999_999_999_999) })]
  api.contactsApi.pay(api.due(ids.dinner), [data.payment(ids.firstPart, data.egp(333_333_333_333_333)), data.payment(ids.taxiPaid, data.egp(333_333_333_333_333), { status: 'pending' })])
  await stubApi(page, api)
  for (const prefix of ['', '/en']) {
    await page.goto(`${prefix}/app/dues`)
    await expect(page.getByTestId('row-pay')).toBeVisible()
    expect(await overflow(page)).toBe(0)
    await page.goto(`${prefix}/app/dues/${ids.dinner}`)
    await expect(page.locator('[data-payment-id]')).toHaveCount(2)
    expect(await overflow(page)).toBe(0)
    await page.goto(`${prefix}/app/dues/${ids.dinner}/pay`)
    await expect(page.getByTestId('payment-save')).toBeVisible()
    expect(await overflow(page)).toBe(0)
    await page.goto(`${prefix}/app/accounts/${accountData.ids.card}/check`)
    await expect(page.getByTestId('check-save')).toBeVisible()
    expect(await overflow(page)).toBe(0)
  }
})
