import { expect, test, type Page } from '@playwright/test'
import * as data from '../../layers/planning/tests/fixtures/debts'
import { DebtsApi } from '../../layers/planning/tests/support/debts-api'
import { stubApi } from './support'

const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${data.today}T09:00:00Z`)))

// On a phone, with the keyboard alone: what more money and the order change, and that both are there on the next visit.
for (const { name, prefix, dir, title, before, after, ends } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', title: 'خطة الديون', before: 'يونيو 2028', after: 'يوليو 2027', ends: 'تنتهي في مارس' },
  { name: 'English', prefix: '/en', dir: 'ltr', title: 'Debt plan', before: 'June 2028', after: 'July 2027', ends: 'done in March' },
]) {
  test(`in ${name}: more money each month, and the smallest first`, async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 780 })
    await stubApi(page, new DebtsApi())
    await page.goto(`${prefix}/app/debts`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible()
    await expect(page.getByTestId('debt-head')).toContainText(before)
    expect(await overflow(page)).toBe(0)

    await page.locator('input[name="extra"]').fill('١٥٠٠')
    await expect(page.getByTestId('debt-head')).toContainText(after)
    await page.locator('input[name="extra"]').press('Tab')
    await page.keyboard.press('Tab')
    await expect(page.locator('[data-method="snowball"]')).toBeFocused()
    await page.keyboard.press('Space')
    await expect(page.locator(`[data-debt="${data.ids.hany}"]`)).toContainText(ends)
    expect(await overflow(page)).toBe(0)

    await page.reload()
    await expect(page.locator('input[name="extra"]')).toHaveValue('1,500')
    await expect(page.locator('[data-method="snowball"]')).toHaveAttribute('aria-pressed', 'true')
    await expect(page.locator(`[data-debt="${data.ids.hany}"]`)).toContainText(ends)
  })
}
