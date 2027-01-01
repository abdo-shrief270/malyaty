import { expect, test, type Page } from '@playwright/test'
import * as data from '../../layers/credit_cards/tests/fixtures/cards'
import { CardsApi } from '../../layers/credit_cards/tests/support/cards-api'
import { stubApi } from './support'

const { ids, egp } = data
const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${data.today}T09:00:00Z`)))

// On a phone, where a card has the least room.
for (const { name, prefix, dir, title, least, paid, added, turns } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', title: 'البطاقات', least: 'الحد الأدنى للسداد', paid: 'تم التسجيل.', added: 'تمت الإضافة.', turns: 'دورك' },
  { name: 'English', prefix: '/en', dir: 'ltr', title: 'Cards', least: 'The least you can pay is', paid: 'Recorded.', added: 'Added.', turns: 'Your turn' },
]) {
  test(`in ${name}: a card is paid, and something is bought on it in instalments`, async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 780 })
    const api = new CardsApi()
    api.suggestions = data.suggestions
    await stubApi(page, api)
    await page.goto(`${prefix}/app/cards`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await expect(page.getByRole('heading', { level: 1, name: 'Gold card' })).toBeVisible()
    await expect(page.getByTestId('card-to-pay')).toContainText(least)
    await expect(page.locator(`[data-instalment-id="${ids.phone}"]`)).toBeVisible()
    expect(await overflow(page)).toBe(0)

    await page.getByTestId('card-pay').click()
    await expect(page.locator('input[name="amount"]')).toHaveValue(/^3,?000$/)
    expect(await overflow(page)).toBe(0)
    await page.locator('[data-testid="transaction-form"] [type="submit"]').click()
    await expect(page.getByTestId('toasts')).toContainText(paid)
    expect(api.calls('POST', '/transactions/transfer')[0]?.body).toMatchObject({ to_account_id: ids.gold, amount: egp(300_000) })

    await page.getByTestId('card-buy').click()
    await page.locator('input[name="title"]').fill('Fridge')
    await page.locator('input[name="price"]').fill('٢٤٠٠٠')
    await page.locator('input[name="count"]').fill('12')
    await expect(page.getByTestId('plan-sums')).toBeVisible()
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('scheduled-save').click()
    await expect(page.getByTestId('toasts')).toContainText(added)
    await expect(page.getByTestId('card-instalments')).toContainText('Fridge')
    expect(api.calls('POST', '/scheduled-items')[0]?.body).toMatchObject({ kind: 'card_installment', amount: egp(200_000) })
  })

  test(`in ${name}: several cards are a list, and a gam'eya shows its turn before it is saved`, async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 780 })
    await stubApi(page, new CardsApi().withSilver())
    await page.goto(`${prefix}/app/cards`)
    await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible()
    await page.locator(`[data-card-id="${ids.silver}"] a`).click()
    await expect(page.getByRole('heading', { level: 1, name: 'Silver card' })).toBeVisible()

    await page.goto(`${prefix}/app/scheduled/new`)
    await page.locator('input[name="kind"][value="gameya"]').check()
    await page.locator('input[name="amount"]').fill('1000')
    await page.locator('input[name="count"]').fill('10')
    await page.locator('input[name="turn"]').fill('3')
    await expect(page.locator('[data-payment="3"]', { hasText: turns })).toBeVisible()
    expect(await overflow(page)).toBe(0)
  })
}

test('what the bank took is recorded with the keyboard alone, and the focus stays in the page', async ({ page }) => {
  const api = new CardsApi()
  api.suggestions = data.suggestions
  await stubApi(page, api)
  await page.goto(`/en/app/cards/${ids.gold}`)
  await page.locator(`[data-suggestion="interest-${ids.november}"]`).getByTestId('suggestion-record').press('Enter')
  await expect(page.locator('dialog[open]')).toBeVisible()
  await page.getByTestId('fee-save').press('Enter')
  await expect(page.locator(`[data-suggestion="interest-${ids.november}"]`)).toHaveCount(0)
  expect(await page.evaluate(() => document.activeElement !== document.body)).toBe(true)
})
