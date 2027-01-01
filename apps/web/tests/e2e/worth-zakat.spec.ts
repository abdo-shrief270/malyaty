import { expect, test, type Page } from '@playwright/test'
import { today, unknownPrices, holdingOf } from '../../layers/holdings/tests/fixtures/holdings'
import { noProfile, withoutNisab } from '../../layers/zakat/tests/fixtures/zakat'
import { ZakatApi } from '../../layers/zakat/tests/support/zakat-api'
import { stubApi } from './support'

const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
const field = (page: Page, name: string) => page.locator(`[name="${name}"]`)
const dialog = (page: Page) => page.locator('dialog[open]')

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${today}T09:00:00Z`)))

// Once on a phone in Arabic, once on a wide screen in English.
for (const { name, prefix, dir, width, words } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', width: 390, words: { world: 'السعر العالمي', car: 'ما دفعته', seen: 'زكاتك', due: '1 رمضان 1448', paid: 'دفعتها كلها' } },
  { name: 'English', prefix: '/en', dir: 'ltr', width: 1360, words: { world: 'world price', car: 'You paid', seen: 'Your zakat', due: '1 Ramadan 1448', paid: 'You paid all of it' } },
]) {
  test(`in ${name}: gold is added, a car gets a new estimate and is sold, and zakat is paid`, async ({ page }) => {
    await page.setViewportSize({ width, height: 860 })
    const api = new ZakatApi()
    api.profile = noProfile
    await stubApi(page, api)

    await page.goto(`${prefix}/app/worth`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await expect(page.getByTestId('net-worth')).toContainText('942,850')
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('worth-plot').press('ArrowLeft')
    await expect(page.getByTestId('worth-chart-shown')).toContainText('939,000')
    await page.getByTestId('worth-plot').hover({ position: { x: 3, y: 60 } })
    await expect(page.getByTestId('worth-chart-shown')).toContainText('911,650')
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('as-table').click()
    await expect(page.getByTestId('net-worth-history')).toContainText('942,850')
    expect(await overflow(page)).toBe(0)

    await page.getByTestId('add-holding').click()
    await field(page, 'name').fill('Necklace')
    await field(page, 'grams').fill('١٢٫٥')
    await expect(page.getByTestId('worth-today')).toContainText('77,500')
    await expect(page.getByTestId('worth-today')).toContainText(words.world)
    expect(await overflow(page)).toBe(0)
    for (const group of ['savings', 'property', 'else', 'gold']) {
      await page.locator(`[data-group="${group}"]`).click()
      expect(await overflow(page)).toBe(0)
    }
    await page.getByTestId('holding-save').click()
    await expect(page.getByTestId('holding-hero')).toContainText('77,500')
    expect(await overflow(page)).toBe(0)

    await page.goto(`${prefix}/app/worth`)
    await page.locator('[data-owned="vehicle"] a').click()
    await expect(page.getByTestId('holding-tiles')).toContainText(words.car)
    await page.getByTestId('holding-value').click()
    await dialog(page).locator('[name="amount"]').fill('390000')
    await dialog(page).getByTestId('value-save').click()
    await expect(page.getByTestId('holding-hero')).toContainText('390,000')
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('holding-end').click()
    await dialog(page).getByTestId('end-save').click()
    await expect(page.getByTestId('holding-ended')).toBeVisible()
    expect(await overflow(page)).toBe(0)

    await page.goto(`${prefix}/app/zakat`)
    await expect(page.getByTestId('zakat-hero')).toContainText(words.seen)
    await page.getByTestId('zakat-start').click()
    await field(page, 'hijri_day').selectOption('1')
    await field(page, 'hijri_month').selectOption('9')
    await field(page, 'hijri_year').selectOption('1447')
    await expect(page.getByTestId('other-calendar')).toContainText('2026')
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('profile-save').click()
    await expect(page.getByTestId('zakat-when')).toContainText(words.due)
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('zakat-part').click()
    await dialog(page).locator('[name="amount"]').fill('4618.75')
    expect(await overflow(page)).toBe(0)
    await dialog(page).getByTestId('zakat-save').click()
    await expect(page.getByTestId('zakat-hero')).toContainText('10,000')
    await page.getByTestId('zakat-paid').click()
    await dialog(page).getByTestId('zakat-save').click()
    await expect(page.getByTestId('zakat-story')).toContainText(words.paid)
    expect(await overflow(page)).toBe(0)
  })
}

test('the price of gold is typed with the keyboard alone, and the focus stays in the page', async ({ page }) => {
  const api = new ZakatApi()
  api.prices = unknownPrices()
  api.holdings = api.holdings.map((holding) => (holding.type === 'gold' ? holdingOf({ ...holding, payout: null }, api.prices) : holding))
  api.estimate = withoutNisab
  await stubApi(page, api)
  await page.goto('/en/app/worth')
  await page.getByTestId('gap-type-price').press('Enter')
  await dialog(page).locator('[name="price"]').fill('6200')
  await dialog(page).locator('[name="price"]').press('Enter')
  await expect(dialog(page)).toHaveCount(0)
  await expect(page.getByTestId('net-worth')).toContainText('942,850')
  await expect(page.getByTestId('gap-price')).toHaveCount(0)
  expect(await page.evaluate(() => document.activeElement !== document.body)).toBe(true)

  await page.goto('/en/app/zakat')
  await expect(page.getByTestId('nisab')).toContainText('we do not know the price of gold')
  await expect(page.getByTestId('zakat-paid')).toHaveCount(0)
})
