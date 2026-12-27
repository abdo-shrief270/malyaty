import { expect, test, type Page } from '@playwright/test'
import * as data from '../../layers/transactions/tests/fixtures/transactions'
import { TransactionsApi } from '../../layers/transactions/tests/support/transactions-api'
import { stubApi } from './support'

const { ids } = data
const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${data.today}T09:00:00Z`)))

for (const { name, prefix, dir, spent, amount, today } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', spent: 'صرفت', amount: '١٢٠٫٥', today: 'اليوم،' },
  { name: 'English', prefix: '/en', dir: 'ltr', spent: 'Spent', amount: '120.5', today: 'Today,' },
]) {
  test(`in ${name}: an expense takes the quick action, an amount and one tap`, async ({ page }) => {
    const api = await stubApi(page, new TransactionsApi())
    await page.goto(`${prefix}/app`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await page.getByTestId('quick-actions').getByRole('link', { name: spent }).click()
    await expect(page.locator('input[name="amount"]')).toBeFocused()
    await page.keyboard.type(amount)
    await page.getByTestId('transaction-save').click()
    await expect(page.locator('[data-testid="day"]', { hasText: today })).toContainText('120.50')
    expect(api.calls('POST', '/transactions').map((call) => call.body?.amount)).toEqual([{ amount: 12_050, currency: 'EGP' }])
  })
}

test('an expense is recorded and split with the keyboard alone', async ({ page }) => {
  const api = await stubApi(page, new TransactionsApi())
  await page.goto('/en/app/transactions/new')
  await expect(page.locator('input[name="amount"]')).toBeFocused()
  await page.keyboard.type('100')
  await page.getByTestId('split-start').press('Enter')
  await page.keyboard.type('60')
  await expect(page.getByTestId('split-left')).toContainText('40')
  await page.locator('[data-testid="split-line"]').nth(1).getByTestId('category-picker').focus()
  await page.keyboard.type('Home')
  await expect(page.getByTestId('category-options')).toBeInViewport()
  await page.keyboard.press('Enter')
  await page.keyboard.press('Tab')
  await page.keyboard.press('Tab')
  await page.keyboard.type('40')
  await page.keyboard.press('Enter')
  await expect(page.locator('[data-transaction-id]').first()).toBeVisible()
  expect(api.calls('POST', '/transactions')[0]?.body).toMatchObject({ lines: [{ amount: data.egp(6_000) }, { amount: data.egp(4_000) }] })
})

test('the filters are in the address, and are there again after looking at one', async ({ page }) => {
  await stubApi(page, new TransactionsApi())
  await page.goto('/en/app/transactions')
  await page.locator('button[data-type="income"]').click()
  await expect(page).toHaveURL(/\?type=income$/)
  await expect(page.locator('[data-transaction-id]')).toHaveCount(1)
  await page.getByRole('link', { name: 'December salary' }).click()
  await expect(page.getByTestId('amount')).toContainText('+18,450.50')
  await page.getByTestId('back').click()
  await expect(page).toHaveURL(/\?type=income$/)
  await page.reload()
  await expect(page.locator('[data-transaction-id]')).toHaveCount(1)
  await page.getByTestId('clear-filters').click()
  await expect(page.locator('[data-transaction-id]')).toHaveCount(9)
})

test('several are changed at once, and a refusal stands next to its row', async ({ page }) => {
  await stubApi(page, new TransactionsApi())
  await page.goto('/en/app/transactions')
  await page.getByTestId('start-choosing').click()
  await page.locator(`[data-transaction-id="${ids.lunch}"]`).click()
  await page.locator(`[data-transaction-id="${ids.toSavings}"]`).click()
  await page.locator('[data-bulk="category"]').click()
  await page.locator('dialog[open]').getByTestId('category-picker').click()
  await page.keyboard.type('Rent')
  await page.keyboard.press('Enter')
  await page.locator('dialog[open]').getByTestId('confirm').click()
  await expect(page.locator(`[data-transaction-id="${ids.toSavings}"]`)).toContainText('Money you moved has no category.')
  await page.getByTestId('leave-out').click()
  await expect(page.getByTestId('bulk-count')).toHaveText('Chosen: 1')
})

test('a template is recorded with one tap', async ({ page }) => {
  const api = await stubApi(page, new TransactionsApi())
  await page.goto('/en/app/transactions/templates')
  await page.locator(`[data-template-id="${ids.coffee}"]`).getByTestId('template-use').dblclick()
  await expect(page.getByTestId('toasts')).toContainText('Recorded.')
  expect(api.calls('POST', `/templates/${ids.coffee}/use`)).toHaveLength(1)
})

test('nothing runs out of a narrow screen', async ({ page }) => {
  const api = new TransactionsApi()
  const huge = { amount: 999_999_999_999_999, currency: 'EGP' }
  api.transactions = [...data.transactions, data.transaction(ids.hidden, huge, { description: 'Averylongwordwithoutanyspacesinitthatgoesonandonandonforever' })]
  await stubApi(page, api)
  for (const width of [390, 320]) {
    await page.setViewportSize({ width, height: 844 })
    for (const path of ['', '/new', '/new?type=transfer', `/${ids.hidden}`, `/${ids.market}`, `/${ids.market}/edit`, '/templates', '/templates/new']) {
      for (const prefix of ['', '/en']) {
        await page.goto(`${prefix}/app/transactions${path}`)
        await expect(page.locator('main [data-testid="page-title"]')).toBeVisible()
        await expect(page.getByTestId('loading')).toHaveCount(0)
        expect(await overflow(page), `${prefix}${path} at ${width}`).toBeLessThanOrEqual(0)
      }
    }
  }
})
