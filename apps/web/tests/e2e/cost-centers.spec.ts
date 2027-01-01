import { expect, test, type Page } from '@playwright/test'
import { egp, ids, today } from '../../layers/cost_centers/tests/fixtures/cost-centers'
import { CostCentersApi } from '../../layers/cost_centers/tests/support/cost-centers-api'
import { stubApi } from './support'

const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
const dialog = (page: Page) => page.locator('dialog[open]')
const field = (page: Page, name: string) => dialog(page).locator(`[name="${name}"]`)

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${today}T09:00:00Z`)))

// Once on a phone in Arabic, once on a wide screen in English.
for (const { name, prefix, dir, width, words } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', width: 390, words: { cost: 'كلفتك هذا العام', since: '500 كم' } },
  { name: 'English', prefix: '/en', dir: 'ltr', width: 1360, words: { cost: 'It cost you this year', since: '500 km since the last time' } },
]) {
  test(`in ${name}: a car is added, gets fuel, and something to remember that is done`, async ({ page }) => {
    await page.setViewportSize({ width, height: 860 })
    const api = new CostCentersApi()
    api.costCenters = []
    await stubApi(page, api)

    await page.goto(`${prefix}/app/assets`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await page.getByTestId('empty-state').getByRole('link').click()
    await page.locator('[name="name"]').fill('Elantra')
    await page.locator('[name="plate"]').fill('1234')
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('asset-save').click()
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Elantra')

    await page.getByTestId('add-log').click()
    await field(page, 'odometer').fill('90750')
    await dialog(page).getByTestId('log-save').click()
    await expect(dialog(page)).toHaveCount(0)
    await page.getByTestId('add-log').click()
    await field(page, 'litres').fill('٤٢')
    await field(page, 'amount').fill('630')
    await field(page, 'odometer').fill('91250')
    await expect(dialog(page)).toContainText(words.since)
    expect(await overflow(page)).toBe(0)
    await expect(dialog(page).getByTestId('log-save')).toContainText('630')
    await dialog(page).getByTestId('account-picker').click()
    await page.getByRole('option').first().click()
    await dialog(page).getByTestId('log-save').click()
    await expect(page.getByTestId('asset-fuel').getByRole('listitem')).toHaveCount(1)
    await expect(page.getByTestId('asset-tiles')).toContainText('91,250')
    expect(Object.values(api.logs)[0]![0]!.expense?.amount).toEqual(egp(63_000))

    await page.getByTestId('add-reminder').click()
    await field(page, 'title').fill('Oil change')
    await field(page, 'odometer').fill('92000')
    await field(page, 'distance').fill('10000')
    expect(await overflow(page)).toBe(0)
    await dialog(page).getByTestId('reminder-form-save').click()
    await page.getByTestId('reminder-open').click()
    await dialog(page).getByTestId('reminder-done').click()
    await dialog(page).getByTestId('reminder-save').click()
    await expect(page.getByTestId('asset-reminders')).toContainText('101,250')
    await expect(page.getByTestId('asset-hero')).toContainText(words.cost)
    expect(await overflow(page)).toBe(0)

    await page.getByTestId('see-logs').click()
    await expect(page.getByTestId('logs').getByRole('listitem')).toHaveCount(2)
    expect(await overflow(page)).toBe(0)
  })
}

test('another cost starts for the car, with the keyboard alone', async ({ page }) => {
  await stubApi(page, new CostCentersApi())
  await page.goto('/en/app/assets')
  await page.getByTestId('add-cost').press('Enter')
  await expect(page).toHaveURL(new RegExp(`cost_center=${ids.car}`))
  await expect(page.getByTestId('transaction-form').locator('select[name="cost_center"]')).toHaveValue(ids.car)
  await page.goto('/en/app/assets')
  await page.getByTestId('add-log').press('Enter')
  await field(page, 'odometer').fill('90800')
  await field(page, 'odometer').press('Enter')
  await expect(dialog(page)).toHaveCount(0)
  await expect(page.getByTestId('asset-tiles')).toContainText('90,800')
  expect(await page.evaluate(() => document.activeElement !== document.body)).toBe(true)
})
