import { expect, test, type Page } from '@playwright/test'
import { today } from '../../layers/currency/tests/fixtures/currency'
import { CurrencyApi } from '../../layers/currency/tests/support/currency-api'
import { stubApi } from './support'

const row = (page: Page, code: string) => page.locator(`[data-currency="${code}"]`)
const path = '/app/settings/exchange-rates'
const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${today}T09:00:00Z`)))

for (const { name, prefix, dir, section, before, after, own } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', section: 'أسعار الصرف', before: '1 ج.م ≈ 1,650.38 ل.ل', after: '1 ج.م ≈ 1,700 ل.ل', own: 'سعرك، لهذا اليوم فقط' },
  { name: 'English', prefix: '/en', dir: 'ltr', section: 'Exchange rates', before: '1 EGP ≈ 1,650.38 LBP', after: '1 EGP ≈ 1,700 LBP', own: 'Your rate, for this day only' },
]) {
  test(`in ${name}: a rate is found, set for the day in the way it is said, and removed again`, async ({ page }) => {
    const api = await stubApi(page, new CurrencyApi())
    await page.goto(`${prefix}/app/settings/profile`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await page.getByTestId('settings-nav').getByRole('link', { name: section }).click()
    await page.locator('input[name="search"]').fill('لبنان')
    await expect(page.locator('[data-currency]')).toHaveCount(1)
    await expect(row(page, 'LBP')).toContainText(before)

    await page.getByTestId('rate-edit-LBP').click()
    await expect(page.getByTestId('rate-input')).toBeFocused()
    await page.keyboard.type('١٬٧٠٠')
    await expect(page.getByTestId('rate-preview').getByTestId('exchange-rate')).toHaveCount(2)
    await page.keyboard.press('Enter')
    await expect(row(page, 'LBP')).toContainText(after)
    await expect(row(page, 'LBP')).toContainText(own)
    expect(api.calls('PUT', '/exchange-rates/override')[0]?.body).toEqual({ on: today, base: 'EGP', quote: 'LBP', rate: '1700' })
    await expect(page.getByTestId('rate-edit-LBP')).toBeFocused()

    await page.getByTestId('rate-remove-LBP').click()
    await page.locator('dialog[open]').getByTestId('confirm').click()
    await expect(row(page, 'LBP')).toContainText(before)
    await expect(page.getByTestId('rate-edit-LBP')).toBeFocused()
  })
}

test('the currency is chosen with the keyboard, over the dialog, and Escape closes only the list', async ({ page }) => {
  await stubApi(page, new CurrencyApi())
  await page.goto(`/en${path}`)
  await page.getByTestId('add-rate').click()
  const picker = page.getByRole('combobox', { name: 'Currency' })
  await expect(picker).toBeFocused()
  await page.keyboard.press('ArrowDown')
  await expect(page.getByTestId('currency-options')).toBeInViewport()
  await page.keyboard.press('Escape')
  await expect(page.getByTestId('currency-options')).toHaveCount(0)
  await expect(page.locator('dialog[open]')).toBeVisible()
  await page.keyboard.type('zimb')
  await page.keyboard.press('Enter')
  await expect(picker).toHaveValue('ZWG · Zimbabwe Gold')
  await page.keyboard.press('Tab')
  await expect(page.getByTestId('rate-input')).toBeFocused()
})

test('a day is typed in the date field without asking for the days on the way', async ({ page }) => {
  const api = await stubApi(page, new CurrencyApi())
  await page.goto(`/en${path}`)
  await expect(page.getByTestId('rates')).toBeVisible()
  await page.getByTestId('day').fill('2026-12-20')
  await expect(page.getByTestId('day-shown')).toHaveText('On 20 Dec 2026')
  await expect(row(page, 'USD')).toContainText('Older daily rate, 18 Dec 2026')
  await page.getByTestId('day').focus()
  for (const key of ['ArrowRight', 'ArrowRight', '2', '0', '2', '5']) await page.keyboard.press(key)
  await expect(page.getByTestId('day-shown')).toHaveText('On 20 Dec 2025')
  expect(api.calls('GET', '/exchange-rates').map((call) => call.query.get('on'))).toEqual([null, '2026-12-20', '2025-12-20'])
})

test('nothing of the page is wider than a phone', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  const api = new CurrencyApi()
  api.own = [{ on: today, base: 'USD', quote: 'EGP', rate: '54.23571234' }]
  await stubApi(page, api)
  for (const prefix of ['', '/en']) {
    await page.goto(`${prefix}${path}`, { waitUntil: 'networkidle' })
    await page.getByTestId('show-all').click()
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('rate-edit-USD').click()
    expect(await page.locator('dialog[open]').evaluate((dialog) => dialog.scrollWidth - dialog.clientWidth)).toBe(0)
    expect(await overflow(page)).toBe(0)
  }
})
