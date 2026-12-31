import { expect, test, type Page } from '@playwright/test'
import { InvoicingApi } from '../../layers/invoicing/tests/support/invoicing-api'
import { egp, today } from '../../layers/projects/tests/fixtures/projects'
import { stubApi } from './support'

const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
const field = (page: Page, name: string) => page.locator(`[name="${name}"]`)
const dialog = (page: Page) => page.locator('dialog[open]')

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${today}T09:00:00Z`)))

// The whole way of a freelancer: once on a phone, once on a wide screen, where the invoice stands beside what is typed.
for (const { name, prefix, dir, width, words } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', width: 390, words: { sheet: 'فاتورة', issues: 'تأخذ', paid: 'المبلغ كاملًا' } },
  { name: 'English', prefix: '/en', dir: 'ltr', width: 1360, words: { sheet: 'Invoice', issues: 'gets its number', paid: 'paid all of it' } },
]) {
  test(`in ${name}: a project, a stage and hours become an invoice that is sent and paid`, async ({ page }) => {
    await page.setViewportSize({ width, height: 860 })
    const api = new InvoicingApi()
    await stubApi(page, api)

    await page.goto(`${prefix}/app/projects/new`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await field(page, 'name').fill('Shop')
    await page.getByTestId('contact-picker').fill('Delta')
    await page.getByRole('option', { name: 'Delta Marketing' }).click()
    await page.locator('[name="billing"][value="hourly"]').check()
    await field(page, 'rate').fill('٣٠٠')
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('project-save').click()

    await expect(page.getByTestId('project')).toBeVisible()
    await page.getByTestId('add-stage').first().click()
    await dialog(page).locator('[name="title"]').fill('Design')
    await dialog(page).locator('[name="amount"]').fill('2000')
    await dialog(page).getByTestId('stage-save').click()
    await expect(page.getByTestId('stages').getByRole('listitem')).toHaveCount(1)
    expect(await overflow(page)).toBe(0)

    await page.getByTestId('project-add-time').click()
    await field(page, 'hours').fill('8')
    await page.getByTestId('time-save').click()
    await page.getByTestId('invoice-hours').click()

    // Its hours are on it already.
    await expect(field(page, 'quantity')).toHaveValue('8')
    await page.getByTestId('add-stage').click()
    await dialog(page).locator('[data-stage]').click()
    await expect(field(page, 'price').nth(1)).toHaveValue('2,000')
    if (width > 1000) await expect(page.getByTestId('sheet')).toContainText(words.sheet)
    expect(await overflow(page)).toBe(0)
    await page.getByTestId(width > 1000 ? 'save-send' : 'save-send-below').click()

    await expect(page.getByTestId('what-happens')).toContainText(words.issues)
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('send-email').click()
    await expect(page.getByTestId('invoice-hero')).toContainText('4,400')
    expect(api.requests.filter(({ path }) => path.endsWith('/send')).length).toBe(1)
    expect(await overflow(page)).toBe(0)

    await page.getByTestId('invoice-pay').click()
    await page.getByTestId('payment-save').click()
    await expect(dialog(page)).toHaveCount(0)
    await expect(page.getByTestId('invoice-hero')).toContainText(words.paid)
    expect(api.requests.find(({ path }) => path.endsWith('/pay'))?.body).toMatchObject({ amount: egp(440_000), occurred_on: today })
  })
}

test('a payment is recorded with the keyboard alone, and the focus stays in the page', async ({ page }) => {
  await stubApi(page, new InvoicingApi())
  await page.goto('/en/app/invoices')
  await page.locator('[data-invoice-id]', { hasText: 'INV-0012' }).getByRole('link').press('Enter')
  await page.getByTestId('invoice-pay').press('Enter')
  await page.locator('dialog[open] [name="amount"]').press('Enter')
  await expect(dialog(page)).toHaveCount(0)
  await expect(page.getByTestId('invoice-hero')).toContainText('paid all of it')
  expect(await page.evaluate(() => document.activeElement !== document.body)).toBe(true)
})
