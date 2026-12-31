import { expect, test, type Page } from '@playwright/test'
import * as data from '../../layers/scheduled/tests/fixtures/scheduled'
import { ScheduledApi } from '../../layers/scheduled/tests/support/scheduled-api'
import { stubApi } from './support'

const { ids } = data
const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
const day = (page: Page, id: string) => page.locator(`[data-occurrence-id="${id}"]`)

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${data.today}T09:00:00Z`)))

// On a phone, where a row has the least room.
for (const { name, prefix, dir, title, kind, paid } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', title: 'المتكرر', kind: 'راتب', paid: 'سُجّل كمدفوع.' },
  { name: 'English', prefix: '/en', dir: 'ltr', title: 'Repeating', kind: 'Salary', paid: 'Recorded as paid.' },
]) {
  test(`in ${name}: what waits is recorded, and a salary is added`, async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 780 })
    const api = await stubApi(page, new ScheduledApi())
    await page.goto(`${prefix}/app/scheduled`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible()
    expect(await overflow(page)).toBe(0)
    await day(page, ids.rentLate).getByTestId('occurrence-confirm').click()
    await page.getByTestId('confirm-save').click()
    await expect(page.getByText(paid)).toBeVisible()
    await expect(day(page, ids.rentLate)).toHaveCount(0)

    await page.getByTestId('add-scheduled').click()
    await page.getByLabel(kind, { exact: true }).check()
    await expect(page.locator('input[name="title"]')).toHaveValue(kind)
    await page.locator('input[name="amount"]').fill('٢٥٠٠٠')
    await page.locator('select[name="often"]').selectOption('other')
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('scheduled-save').click()
    await expect(page.getByRole('heading', { level: 1, name: kind })).toBeVisible()
    expect(await overflow(page)).toBe(0)
    expect(api.calls('POST', '/scheduled-items')[0]?.body).toMatchObject({ amount: data.egp(2_500_000), schedule: { starts_on: data.today } })
  })
}

test('a day is skipped with the keyboard alone, and the focus stays in the page', async ({ page }) => {
  await stubApi(page, new ScheduledApi())
  await page.goto(`/en/app/scheduled/${ids.rent}`)
  await day(page, ids.rentLater).getByTestId('occurrence-skip').press('Enter')
  await expect(page.locator('dialog[open]')).toBeVisible()
  await page.locator('dialog[open]').getByTestId('confirm').press('Enter')
  await expect(day(page, ids.rentLater)).toHaveAttribute('data-status', 'skipped')
  expect(await page.evaluate(() => document.activeElement !== document.body)).toBe(true)
})
