import { readFile } from 'node:fs/promises'
import { expect, test, type Page } from '@playwright/test'
import * as data from '../../layers/reports/tests/fixtures/reports'
import { ReportsApi } from '../../layers/reports/tests/support/reports-api'
import { stubApi } from './support'

const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${data.today}T09:00:00Z`)))

for (const { name, prefix, title, flow } of [
  { name: 'Arabic', prefix: '', title: 'المصروفات في 2026', flow: 'الداخل والخارج في 2026' },
  { name: 'English', prefix: '/en', title: 'Spending in 2026', flow: 'Money in and out in 2026' },
]) {
  test(`in ${name}: from the reports to one of my own, and its file`, async ({ page }) => {
    await stubApi(page, new ReportsApi())
    await page.goto(`${prefix}/app/reports`)
    await page.getByTestId('make-report').click()
    await expect(page.getByTestId('custom-report')).toContainText(title)
    await page.locator('select[name="show"]').selectOption('flow')
    await page.locator('select[name="by"]').selectOption('month')
    await expect(page).toHaveURL(/show=flow&by=month/)
    await page.reload()
    await expect(page.getByTestId('custom-report')).toContainText(flow)

    const saving = page.waitForEvent('download')
    await page.getByTestId('save-csv').click()
    // The page is not held up by it.
    await page.locator('select[name="show"]').selectOption('spending')
    await expect(page.getByTestId('custom-report')).toContainText(title)
    const file = await saving
    expect(file.suggestedFilename()).toBe('spending-by-category-2026-01-01-to-2026-12-31.csv')
    expect(await readFile((await file.path())!, 'utf8')).toContain('the file')
    await expect(page.getByTestId('file-status')).toContainText(file.suggestedFilename())
  })

  test(`in ${name}: bars start with the text, and nothing is wider than a phone`, async ({ page }) => {
    const api = await stubApi(page, new ReportsApi())
    const huge = data.egp(999_999_999_999_999)
    const long = 'Everything that was paid for the house by the sea and its garden, year after year'
    await page.goto(`${prefix}/app/reports/make`)
    const entry = page.locator('[data-entry]').nth(1)
    const [track, bar] = [(await entry.locator('.custom-bar').boundingBox())!, (await entry.locator('.custom-bar > span').boundingBox())!]
    if (prefix) expect(Math.abs(track.x - bar.x)).toBeLessThan(1)
    else expect(Math.abs(track.x + track.width - bar.x - bar.width)).toBeLessThan(1)

    // A bar is half as long as another only when both could be as long as each other, however long the amounts beside them are.
    for (const width of [390, 1280]) {
      await page.setViewportSize({ width, height: 800 })
      const tracks = await page.locator('.custom-bar').evaluateAll((all) => all.map((item) => Math.round(item.getBoundingClientRect().width)))
      expect(new Set(tracks).size, `tracks at ${width}: ${tracks.join()}`).toBe(1)
    }

    api.custom = ({ show }) => {
      const report = show === 'flow' ? data.customFlow : data.customSpending
      const all = show === 'flow' ? { amount: huge, income: huge, expense: huge } : { amount: huge }
      return { ...report, total: { ...report.total, ...all }, entries: report.entries.map((item) => ({ ...item, ...all, name: long })), not_counted: data.notCounted.map((item) => ({ ...item, amount: huge })) }
    }
    for (const width of [360, 768, 1024, 1280]) {
      await page.setViewportSize({ width, height: 800 })
      for (const show of ['spending', 'flow']) {
        await page.goto(`${prefix}/app/reports/make?show=${show}`)
        await expect(page.getByTestId('custom-total')).toBeVisible()
        expect(await overflow(page), `${show} at ${width}`).toBeLessThanOrEqual(0)
      }
    }
  })
}
