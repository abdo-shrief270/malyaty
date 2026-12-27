import { expect, test, type Page } from '@playwright/test'
import { ids as accountIds } from '../../layers/accounts/tests/fixtures/accounts'
import { ids as contactIds } from '../../layers/contacts/tests/fixtures/contacts'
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

for (const { digits, prefix } of [{ digits: '5000', prefix: '/en' }, { digits: '٥٠٠٠', prefix: '' }]) {
  test(`typing ${digits} over an amount that was reached with the Tab key replaces it`, async ({ page }) => {
    const api = await stubApi(page, new TransactionsApi())
    await page.goto(`${prefix}/app/transactions/${ids.salary}/edit`)
    const amount = page.locator('input[name="amount"]')
    await expect(amount).toHaveValue('18,450.50')
    await page.locator('input[data-type="income"]').focus()
    await page.keyboard.press('Tab')
    await expect(amount).toBeFocused()
    await page.keyboard.type(digits)
    await expect(amount).toHaveValue(digits)
    await page.keyboard.press('Enter')
    await expect.poll(() => api.calls('PATCH', `/transactions/${ids.salary}`).length).toBe(1)
    expect(api.calls('PATCH', `/transactions/${ids.salary}`)[0]!.body).toMatchObject({ amount: data.egp(500_000) })
  })
}

test('an amount is replaced backwards, by a program that fills forms and with a click in its middle', async ({ page }) => {
  await stubApi(page, new TransactionsApi())
  await page.goto(`/en/app/transactions/${ids.salary}/edit`)
  const amount = page.locator('input[name="amount"]')
  await page.locator('[data-field="account"] input').focus()
  await page.keyboard.press('Shift+Tab')
  await expect(amount).toBeFocused()
  await page.keyboard.type('4950')
  await page.keyboard.press('Tab')
  await expect(amount).toHaveValue('4,950')
  // It gives the focus, selects and puts the text in, without a pause.
  await amount.fill('6700')
  await page.keyboard.press('Tab')
  await expect(amount).toHaveValue('6,700')
  await amount.evaluate((input: HTMLInputElement) => {
    input.focus()
    input.select()
    document.execCommand('insertText', false, '1234567')
  })
  await page.keyboard.press('Tab')
  await expect(amount).toHaveValue('1,234,567')

  // Where the pointer is in the digits, there is the caret.
  const left = await amount.evaluate((input: HTMLInputElement) => {
    const style = getComputedStyle(input)
    const pen = document.createElement('canvas').getContext('2d')!
    pen.font = `${style.fontWeight} ${style.fontSize} ${style.fontFamily}`
    return parseFloat(style.paddingInlineStart) + pen.measureText('1,234,').width
  })
  await amount.click({ position: { x: left, y: 20 } })
  await page.keyboard.type('9')
  await expect(amount).toHaveValue('12349567')
})

test('a rate that was reached with the Tab key is replaced as well', async ({ page }) => {
  const api = new TransactionsApi()
  api.transactions = data.transactions.map((item) => (item.id === ids.hosting ? { ...item, fx_typed: { rate: '1049.5', per: 'USD' } } : item))
  await stubApi(page, api)
  await page.goto(`/en/app/transactions/${ids.hosting}/edit`)
  await expect(page.getByTestId('rate-input')).toHaveValue('1049.5')
  await page.locator('[data-field="account"] input').focus()
  for (let at = 0; at < 4 && !(await page.getByTestId('rate-input').evaluate((input) => input === document.activeElement)); at++) await page.keyboard.press('Tab')
  await page.keyboard.type('50')
  await expect(page.getByTestId('rate-input')).toHaveValue('50')
})

test('on a phone the bar at the bottom covers nothing that has the focus', async ({ page }) => {
  await stubApi(page, new TransactionsApi())
  await page.setViewportSize({ width: 390, height: 664 })
  // How far what has the focus reaches under the bar.
  const under = (bar: string) =>
    page.evaluate((id) => {
      const [own, over] = [document.activeElement!, document.querySelector(`[data-testid="${id}"]`)!]
      return own === document.body || over.contains(own) || own.contains(over) ? 0 : own.getBoundingClientRect().bottom - over.getBoundingClientRect().top
    }, bar)
  for (const prefix of ['', '/en']) {
    await page.goto(`${prefix}/app/transactions/new`)
    await expect(page.locator('input[name="amount"]')).toBeFocused()
    await page.getByTestId('more-fields').click()
    await page.locator('input[name="amount"]').focus()
    await page.evaluate(() => window.scrollTo(0, 0))
    for (let at = 0; at < 14; at++) {
      await page.keyboard.press('Tab')
      expect(await under('transaction-bar'), `field ${at}`).toBeLessThanOrEqual(0)
    }
    await page.goto(`${prefix}/app/transactions`)
    await page.getByTestId('start-choosing').click()
    await page.locator('[data-transaction-id]').nth(2).click()
    for (let at = 0; at < 6; at++) {
      await page.keyboard.press('Tab')
      expect(await under('bulk'), `row ${at}`).toBeLessThanOrEqual(0)
    }
  }
})

test('a tag is chosen for several without the list covering the buttons', async ({ page }) => {
  const api = await stubApi(page, new TransactionsApi())
  await page.goto('/en/app/transactions')
  await page.getByTestId('start-choosing').click()
  await page.locator(`[data-transaction-id="${ids.gift}"]`).click()
  await page.locator('[data-bulk="tags"]').click()
  const dialog = page.locator('dialog[open]')
  await dialog.getByTestId('tag-picker').click()
  await page.getByTestId('tag-options').locator('[role="option"]').first().click()
  await expect(page.getByTestId('tag-options')).toHaveCount(0)
  await dialog.getByTestId('confirm').click({ timeout: 2000 })
  await expect(dialog).toHaveCount(0)
  expect(api.calls('POST', '/transactions/bulk')).toHaveLength(1)
})

test('an account and a contact lead to what is recorded with them, and to a new one', async ({ page }) => {
  await stubApi(page, new TransactionsApi())
  await page.goto(`/en/app/accounts/${accountIds.dollars}`)
  await page.getByTestId('account-transactions').click()
  await expect(page.locator('[data-transaction-id]')).toHaveCount(1)
  await page.getByTestId('add-transaction').click()
  await expect(page.locator('[data-field="account"] input')).toHaveValue('Dollars')
  await page.goto(`/en/app/contacts/${contactIds.delta}`)
  await page.getByTestId('contact-add-transaction').click()
  await expect(page.getByTestId('contact-picker')).not.toHaveValue('')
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
