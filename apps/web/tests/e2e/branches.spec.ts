import { expect, test, type Page } from '@playwright/test'
import { ids as accountIds, today } from '../../layers/accounts/tests/fixtures/accounts'
import { ids } from '../../layers/branches/tests/fixtures/branches'
import { BranchesApi } from '../../layers/branches/tests/support/branches-api'
import { stubApi } from './support'

const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
const dialog = (page: Page) => page.locator('dialog[open]')
const field = (page: Page, name: string) => dialog(page).locator(`[name="${name}"]`)

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${today}T09:00:00Z`)))

// Once on a phone in Arabic, once on a wide screen in English.
for (const { name, prefix, dir, width, out } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', width: 390, out: 'الخارج' },
  { name: 'English', prefix: '/en', dir: 'ltr', width: 1360, out: 'Out' },
]) {
  test(`in ${name}: a branch gets its accounts, a department a part, and a new expense both`, async ({ page }) => {
    await page.setViewportSize({ width, height: 860 })
    const api = new BranchesApi()
    await stubApi(page, api)

    await page.goto(`${prefix}/app/branches`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await expect(page.locator(`[data-branch-id="${ids.maadi}"]`)).toContainText(out)
    await expect(page.getByTestId('month-after')).toHaveCount(0)
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('add-branch').click()
    await field(page, 'name').fill('Giza')
    await field(page, `account-${accountIds.cash}`).check()
    expect(await overflow(page)).toBe(0)
    await dialog(page).getByTestId('branch-save').click()
    await expect(dialog(page)).toHaveCount(0)
    await expect(page.getByTestId('branches')).toContainText('Giza')
    const giza = api.branches.at(-1)!
    expect(giza.accounts.map(({ id }) => id)).toEqual([accountIds.cash])

    await page.getByTestId('to-departments').click()
    await expect(page.getByTestId('departments')).toBeVisible()
    await page.getByTestId('add-department').click()
    await field(page, 'name').fill('Events')
    await field(page, 'parent').selectOption(ids.sales)
    await dialog(page).getByTestId('department-save').click()
    await expect(page.getByTestId('departments')).toContainText('Events')
    expect(await overflow(page)).toBe(0)
    const events = api.departments.find((one) => one.name === 'Events')!

    await page.goto(`${prefix}/app/transactions/new?type=expense&account=${accountIds.cash}`)
    const form = page.getByTestId('transaction-form')
    await expect(form.locator('select[name="branch"]')).toHaveValue(giza.id)
    await form.locator('[name="amount"]').fill('120')
    await page.getByTestId('more-fields').click()
    await form.locator('select[name="department"]').selectOption(events.id)
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('transaction-save').click()
    await expect.poll(() => api.calls('POST', '/transactions').map(({ body }) => body)).toMatchObject([{ branch_id: giza.id, lines: [{ department_id: events.id }] }])
  })
}

test('a branch in use is archived instead of deleted, with the keyboard alone', async ({ page }) => {
  const api = new BranchesApi()
  await stubApi(page, api)
  await page.goto('/en/app/branches')
  await page.locator(`[data-branch-id="${ids.nasr}"]`).getByTestId('branch-more').press('Enter')
  await dialog(page).getByTestId('branch-delete').press('Enter')
  await dialog(page).getByTestId('confirm').press('Enter')
  await expect(dialog(page)).toContainText('so it cannot be deleted. You can archive it')
  await dialog(page).getByTestId('confirm').press('Enter')
  await expect(page.locator(`[data-archived-id="${ids.nasr}"]`)).toBeVisible()
  await expect(page.getByTestId('add-branch')).toBeFocused()
  await page.getByTestId('unit-restore').press('Enter')
  await expect(page.locator(`[data-branch-id="${ids.nasr}"]`)).toBeVisible()
  // The one that is back has it.
  await expect(page.locator(`[data-branch-id="${ids.nasr}"]`).getByTestId('branch-more')).toBeFocused()
})
