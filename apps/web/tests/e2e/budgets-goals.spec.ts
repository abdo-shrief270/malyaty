import { expect, test, type Page } from '@playwright/test'
import { ids as budgetIds } from '../../layers/budgets/tests/fixtures/budgets'
import { egp, ids, today } from '../../layers/goals/tests/fixtures/goals'
import { GoalsApi } from '../../layers/goals/tests/support/goals-api'
import { stubApi } from './support'

const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
const field = (page: Page, name: string) => page.locator(`[name="${name}"]`)
const dialog = (page: Page) => page.locator('dialog[open]')

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${today}T09:00:00Z`)))

// Once on a phone in Arabic, once on a wide screen in English.
for (const { name, prefix, dir, width, words } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', width: 390, words: { left: 'ما زال بإمكانك صرف', starts: 'تبدأ الطريقة الجديدة من هذا الشهر', share: 'بقي لتوزّعه', monthly: 'شهريًا تكفي للوصول' } },
  { name: 'English', prefix: '/en', dir: 'ltr', width: 1360, words: { left: 'You can still spend', starts: 'The new way starts this month', share: 'Still to share out', monthly: 'a month gets you there' } },
]) {
  test(`in ${name}: a plan with limits becomes one with envelopes, and a goal gets money`, async ({ page }) => {
    await page.setViewportSize({ width, height: 860 })
    const api = new GoalsApi()
    api.plan('none').limits = []
    api.envelopes = {}
    await stubApi(page, api)

    await page.goto(`${prefix}/app/budgets`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await page.getByTestId('empty-state').getByRole('link').click()
    const row = page.locator(`[data-plan-row="${budgetIds.groceries}"] input`)
    await row.fill('٦٠٠٠')
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('save-plan').click()
    await expect(page.getByTestId('budget-figure')).toContainText(words.left)
    await expect(page.getByTestId('budget-figure')).toContainText('2,800')
    expect(await overflow(page)).toBe(0)

    await page.getByTestId('month-before').click()
    await expect(page).toHaveURL(/month=2026-11/)
    await expect(page.getByTestId('no-plan')).toBeVisible()
    await page.goBack()

    await page.getByTestId('change-plan').click()
    await page.getByTestId('way-envelope').check()
    await row.fill('7000')
    await expect(page.getByTestId('to-share')).toContainText('15,000')
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('save-plan').click()
    await expect(dialog(page)).toContainText(words.starts)
    await dialog(page).getByTestId('confirm').click()
    await expect(page.getByTestId('budget-figure')).toContainText(words.share)
    await page.getByTestId('envelope-add').click()
    await dialog(page).locator('[name="amount"]').fill('500')
    await dialog(page).getByTestId('envelope-save').click()
    await expect(page.getByTestId('budget-figure')).toContainText('14,500')
    expect(await overflow(page)).toBe(0)

    await page.goto(`${prefix}/app/goals/new`)
    await field(page, 'name').fill('Bike')
    await field(page, 'amount').fill('6000')
    await field(page, 'day').fill('2027-05-31')
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('goal-save').click()
    await page.getByTestId('put-aside').click()
    await dialog(page).locator('[name="amount"]').fill('1200')
    expect(await overflow(page)).toBe(0)
    await dialog(page).getByTestId('contribution-save').click()
    await expect(page.getByTestId('goal-hero')).toContainText('1,200')
    await expect(page.getByTestId('contributions').getByRole('listitem')).toHaveCount(1)
    expect(await overflow(page)).toBe(0)
    await page.goto(`${prefix}/app/goals`)
    await expect(page.getByTestId('goals')).toContainText(words.monthly)
    expect(await overflow(page)).toBe(0)
  })
}

test('money is put aside with the keyboard alone, and the focus stays in the page', async ({ page }) => {
  const api = new GoalsApi()
  await stubApi(page, api)
  await page.goto('/en/app/goals')
  await page.locator(`[data-goal-id="${ids.aswan}"]`).getByTestId('put-aside').press('Enter')
  await dialog(page).locator('[name="amount"]').fill('100')
  await dialog(page).locator('[name="amount"]').press('Enter')
  await expect(dialog(page)).toHaveCount(0)
  await expect(page.locator(`[data-goal-id="${ids.aswan}"]`)).toContainText('15,100')
  expect(api.contributions[ids.aswan]![0]!.amount).toEqual(egp(10_000))
  expect(await page.evaluate(() => document.activeElement !== document.body)).toBe(true)
})
