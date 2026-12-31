import { expect, test, type Page } from '@playwright/test'
import * as data from '../../layers/reports/tests/fixtures/reports'
import { ReportsApi } from '../../layers/reports/tests/support/reports-api'
import { stubApi } from './support'

const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${data.today}T09:00:00Z`)))

for (const { name, prefix, dir, spent } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', spent: 'صرفت' },
  { name: 'English', prefix: '/en', dir: 'ltr', spent: 'You spent' },
]) {
  test(`in ${name}: from the home page to a report, to the transactions behind a number and back`, async ({ page }) => {
    await stubApi(page, new ReportsApi())
    await page.goto(`${prefix}/app`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await page.getByTestId('all-categories').click()
    await expect(page.getByTestId('report-sentence')).toContainText(spent)
    await page.locator('select[name="period"]').selectOption('last-month')
    await expect(page).toHaveURL(/period=last-month/)
    await page.locator('[data-entry="none"]').getByRole('link').click()
    await expect(page).toHaveURL(/\/app\/transactions\?type=expense&status=posted&uncategorised=true&from=2026-11-01&to=2026-11-30/)
    await page.goBack()
    await expect(page.locator('select[name="period"]')).toHaveValue('last-month')
  })

  test(`in ${name}: time runs from left to right, and shares start with the text`, async ({ page }) => {
    await stubApi(page, new ReportsApi())
    await page.goto(`${prefix}/app/reports?view=cash-flow`)
    const ticks = page.locator('figure span[style]')
    await expect(ticks).toHaveCount(2)
    const [start, end] = [await ticks.nth(0).boundingBox(), await ticks.nth(1).boundingBox()]
    expect(start!.x).toBeLessThan(end!.x)
    await page.goto(`${prefix}/app/reports`)
    const [track, bar] = [page.locator('[data-testid="share-bar"] rect').nth(0), page.locator('[data-testid="share-bar"] rect').nth(1)]
    const [whole, part] = [(await track.boundingBox())!, (await bar.boundingBox())!]
    if (dir === 'ltr') expect(Math.abs(whole.x - part.x)).toBeLessThan(1)
    else expect(Math.abs(whole.x + whole.width - part.x - part.width)).toBeLessThan(1)
  })

  test(`in ${name}: nothing is wider than a phone, also 60 months of 15 digits`, async ({ page }) => {
    const api = await stubApi(page, new ReportsApi())
    // The most that 60 of can still be added up.
    const huge = 149_999_999_999_999
    api.trend = (period, interval) => data.trend(period, interval, () => [huge, huge - 1])
    api.cashFlow = (period, interval) => data.cashFlow(period, -huge, (index) => (index % 2 ? { income: huge, moved_in: 5, rate_difference: 7 } : { expense: huge, moved_out: 5 }), { interval, is_converted: true, missing_currencies: ['USD', 'KWD'] })
    api.byCategory = () => ({ ...data.byCategory, total: data.egp(huge), categories: data.byCategory.categories.map((entry) => ({ ...entry, amount: data.egp(huge) })) })
    api.widgets = { month_summary: { ...data.monthSummary, income: data.egp(huge), expense: data.egp(huge) }, top_categories: { ...data.topCategories, categories: data.topCategories.categories.map((entry) => ({ ...entry, amount: data.egp(huge) })) } }
    for (const width of [360, 1024, 1280]) {
      await page.setViewportSize({ width, height: 800 })
      for (const view of ['by-category', 'trend', 'cash-flow']) {
        await page.goto(`${prefix}/app/reports?view=${view}&period=days&from=2022-01-01&to=2026-12-31`)
        await expect(page.getByTestId('report-sentence')).toBeVisible()
        expect(await overflow(page), `${view} at ${width}`).toBeLessThanOrEqual(0)
      }
      await page.goto(`${prefix}/app`)
      await expect(page.getByTestId('top-total')).toBeVisible()
      expect(await overflow(page), `home at ${width}`).toBeLessThanOrEqual(0)
    }
  })
}

test('the home page is arranged with the keyboard alone, and stays that way', async ({ page }) => {
  await stubApi(page, new ReportsApi())
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/en/app')
  await expect(page.getByTestId('top-total')).toBeVisible()
  await page.getByTestId('arrange-home').press('Enter')
  const up = page.getByRole('button', { name: 'Move up: Where it went' })
  for (const place of [3, 2, 1]) {
    await up.press('Enter')
    await expect(page.getByTestId('arrange-spoken')).toHaveText(`Where it went: place ${place} of 4`)
  }
  // At the top this one is off, and the other has the focus.
  await expect(page.getByRole('button', { name: 'Move down: Where it went' })).toBeFocused()
  for (let tab = 0; tab < 4; tab++) await page.keyboard.press('Tab')
  await expect(page.getByRole('button', { name: 'Hide: Account balances' })).toBeFocused()
  await page.keyboard.press('Enter')
  // An arrangement that is not saved does not go away by Escape.
  await page.keyboard.press('Escape')
  await page.getByTestId('unsaved').getByTestId('cancel').click()
  await page.getByTestId('arrange-save').press('Enter')
  await expect(page.getByTestId('arrange-dialog')).toBeHidden()
  await expect(page.getByTestId('arrange-home')).toBeFocused()
  await page.reload()
  await expect(page.locator('[data-widget]').first()).toHaveAttribute('data-widget', 'top_categories')
  await expect(page.locator('[data-widget]')).toHaveCount(3)
})

test.describe('on a touch screen', () => {
  test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true })

  test('what is pressed is large enough for a finger', async ({ page }) => {
    await stubApi(page, new ReportsApi())
    for (const view of ['by-category', 'trend', 'cash-flow']) {
      await page.goto(`/en/app/reports?view=${view}`)
      await expect(page.getByTestId('report-sentence')).toBeVisible()
      // A button may look smaller: what counts is that a finger 21px above or below its middle still presses it.
      const small = await page.locator('main :is(button, select, a:not([data-testid="entries-link"]))').evaluateAll((all) =>
        all
          .filter((item) => {
            item.scrollIntoView({ block: 'center' })
            const { left, top, width, height } = item.getBoundingClientRect()
            const answers = (offset: number) => item.contains(document.elementFromPoint(left + width / 2, top + height / 2 + offset))
            return height && height < 44 && !(answers(-21) && answers(21))
          })
          .map((item) => item.outerHTML.slice(0, 120)),
      )
      expect(small).toEqual([])
    }
  })
})
