import { expect, test, type Page } from '@playwright/test'
import { account, ids as accountIds } from '../../layers/accounts/tests/fixtures/accounts'
import { ids, noorPays, salaryWaits, today } from '../../layers/forecast/tests/fixtures/planned'
import { PlannedApi } from '../../layers/forecast/tests/support/planned-api'
import { stubApi } from './support'

const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
const dialog = (page: Page) => page.locator('dialog[open]')
const withMoney = () => {
  const api = new PlannedApi()
  api.accounts = [account({ id: accountIds.bank, type: 'bank', name: 'Nile Bank', amount: 4_625_000 })]
  api.movements = [salaryWaits, noorPays, ...api.movements].sort((a, b) => a.on.localeCompare(b.on))
  return api
}

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${today}T09:00:00Z`)))

// Once on a phone in Arabic, once on a wide screen in English.
for (const { name, prefix, dir, width, words } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', width: 390, words: { until: 'حتى راتبك يوم 28 يناير', lowest: 'قبل راتبك بيومين', falls: 'ينزل رصيدك إلى', month: 'يناير 2027', next: 'التالي' } },
  { name: 'English', prefix: '/en', dir: 'ltr', width: 1360, words: { until: 'until payday on 28 January', lowest: '2 days before your salary', falls: 'your balance would fall to', month: 'January 2027', next: 'Next' } },
]) {
  test(`in ${name}: from what can be spent to a try that is kept, and the calendar`, async ({ page }) => {
    await page.setViewportSize({ width, height: 860 })
    const isPhone = width < 768
    await stubApi(page, withMoney())

    await page.goto(`${prefix}/app`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await expect(page.getByTestId('hero')).toContainText('27,000')
    await expect(page.getByTestId('hero')).toContainText(words.until)
    await expect(page.getByTestId('hero').getByTestId('waiting-income').getByRole('link')).toHaveAttribute('href', `${prefix}/app/scheduled/${ids.salary}`)
    await expect(page.getByTestId('forecast-widget').getByTestId('line-first')).toBeVisible()
    await expect(page.getByTestId('upcoming').getByRole('listitem')).toHaveCount(5)
    expect(await overflow(page)).toBe(0)

    await page.getByTestId('safe-how').click()
    await expect(page).toHaveURL(/\/app\/ahead#worked-out$/)
    await expect(page.getByTestId('worked-out')).toBeInViewport()
    await expect(page.getByTestId('lowest')).toContainText(words.lowest)
    await page.getByTestId('chart-days').hover()
    await expect(page.getByTestId('chart-tip')).toBeVisible()
    expect(await overflow(page)).toBe(0)

    await page.getByTestId('try-else').click()
    await dialog(page).locator('[name="title"]').fill('x')
    await dialog(page).locator('[name="amount"]').fill('٥٠٠٠')
    await dialog(page).locator('[name="day"]').fill('2027-02-10')
    await expect(page.getByTestId('scenario-preview')).toContainText(words.falls)
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('scenario-save').click()
    await expect(dialog(page)).toHaveCount(0)
    await expect(page.getByTestId('line-second')).toBeAttached()
    await expect(page).toHaveURL(/scenario=/)
    await page.locator('[data-span="12"]').click()
    await expect(page).toHaveURL(/months=12/)
    await page.getByTestId('as-table').click()
    await expect(page.getByTestId('forecast-table').locator('tbody tr')).toHaveCount(13)
    expect(await overflow(page)).toBe(0)

    await page.goto(`${prefix}/app/calendar`)
    await expect(page.getByTestId('month')).toHaveText(words.month)
    await expect(page.getByTestId('day-list')).toBeVisible({ visible: isPhone })
    if (isPhone) await expect(page.getByTestId('day-list')).toContainText(words.next)
    await page.locator('[data-day="2027-01-20"]').click()
    await expect(page.getByTestId(isPhone ? 'day-list' : 'day-dialog').locator('li a')).toHaveAttribute('href', `${prefix}/app/scheduled/${ids.rent}`)
    expect(await overflow(page)).toBe(0)
    if (!isPhone) await page.getByTestId('day-close').click()
    await page.getByTestId('month-after').click()
    await expect(page).toHaveURL(/month=2027-02/)
    await expect(page.locator('[data-day="2027-02-28"]')).toBeVisible()

    await page.getByTestId('to-phone').click()
    await page.getByTestId('feed-make').click()
    await expect(page.getByTestId('feed-open')).toHaveAttribute('href', /^webcal:/)
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('feed-revoke').click()
    await dialog(page).getByTestId('confirm').click()
    await expect(page.getByTestId('feed-ready')).toHaveCount(0)
    await expect(page.locator('[data-feed]')).toHaveCount(0)
  })
}

test('the days of the chart and of the month are reached with the keyboard alone', async ({ page }) => {
  await stubApi(page, withMoney())
  await page.goto('/en/app/ahead')
  await page.getByTestId('chart-days').focus()
  await page.keyboard.press('End')
  await expect(page.getByTestId('chart-tip')).toContainText('12 April')
  await page.goto('/en/app/calendar')
  await page.locator('[data-day="2027-01-14"]').press('Enter')
  await expect(page.getByTestId('day-dialog')).toContainText('Al Noor')
  await page.keyboard.press('Escape')
  await expect(page.locator('[data-day="2027-01-14"]')).toBeFocused()
})
