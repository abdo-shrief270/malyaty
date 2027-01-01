import { expect, test, type Page } from '@playwright/test'
import { ids } from '../../layers/people_ledger/tests/fixtures/people'
import { SplitsApi } from '../../layers/shared_expenses/tests/support/splits-api'
import { stubApi } from './support'

const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
const field = (page: Page, name: string) => page.locator(`[name="${name}"]`)
async function choose(page: Page, name: string): Promise<void> {
  await page.getByTestId('contact-picker').fill(name)
  await page.getByRole('option', { name, exact: true }).click()
}

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date('2026-12-22T09:00:00Z')))

// Money is lent and paid back in part, and a dinner is split: once on a phone, once on a wide screen.
for (const { name, language, prefix, dir, width, sara, hany } of [
  { name: 'Arabic', language: 'ar', prefix: '', dir: 'rtl', width: 390, sara: 'سارة', hany: 'هاني' },
  { name: 'English', language: 'en', prefix: '/en', dir: 'ltr', width: 1360, sara: 'Sara', hany: 'Hany' },
] as const) {
  test(`in ${name}: lent, paid back, and a cost that is split`, async ({ page }) => {
    await page.setViewportSize({ width, height: 860 })
    const api = new SplitsApi(undefined, language)
    await stubApi(page, api)

    await page.goto(`${prefix}/app/people`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await expect(page.locator('[data-person-id]')).toHaveCount(4)
    expect(await overflow(page)).toBe(0)

    await page.getByTestId('lend').click()
    await choose(page, sara)
    await field(page, 'amount').fill('٢٠٠')
    await expect(page.getByTestId('happens')).toContainText('200')
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('loan-save').click()
    const row = page.locator(`[data-direction="receivable"][data-person-id="${ids.sara}"]`)
    await expect(row).toContainText('650')

    // The page of the person has the loan, and takes what is paid back.
    await row.getByRole('link').click()
    await expect(page.locator('[data-due-id]')).toHaveCount(2)
    await page.locator('[data-due-id]', { hasText: '200' }).getByTestId('row-pay').click()
    await field(page, 'amount').fill('50')
    await expect(page.getByTestId('payment-apart')).toBeVisible()
    await page.getByTestId('payment-save').click()
    await page.getByTestId('open-loan').click()
    await expect(page.getByTestId('loan-remaining')).toContainText('150')
    await expect(page.getByTestId('why-not')).toBeVisible()
    expect(await overflow(page)).toBe(0)

    await page.goto(`${prefix}/app/shared-expenses/new`)
    await field(page, 'title').fill('Taxi')
    await field(page, 'amount').fill('100')
    for (const person of [sara, hany]) {
      await page.getByTestId('add-person').click()
      await choose(page, person)
    }
    await expect(page.locator('[data-figure="own"]')).toContainText('33.34')
    await expect(page.locator('[data-figure="back"]')).toContainText('66.66')
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('split-save').click()
    await expect(page.getByTestId('split')).toBeVisible()
    await expect(page.locator('[data-share]')).toHaveCount(3)
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('split-transaction').click()
    await page.getByTestId('open-holder').click()
    await expect(page.getByTestId('split')).toBeVisible()
  })
}

test('a cost is split with the keyboard alone, and the focus stays in the page', async ({ page }) => {
  await stubApi(page, new SplitsApi())
  await page.goto('/en/app/people')
  await page.getByTestId('split').press('Enter')
  await field(page, 'title').fill('Taxi')
  await field(page, 'amount').fill('90')
  await page.getByTestId('add-person').press('Enter')
  await expect(page.getByTestId('contact-picker')).toBeFocused()
  await page.getByTestId('contact-picker').fill('Karim')
  await expect(page.getByRole('option', { name: 'Karim', exact: true })).toBeVisible()
  await page.getByTestId('contact-picker').press('Enter')
  await expect(page.getByTestId('add-person')).toBeFocused()
  await page.getByTestId('split-save').press('Enter')
  await expect(page.getByTestId('split')).toBeVisible()
  expect(await page.evaluate(() => document.activeElement !== document.body)).toBe(true)
})
