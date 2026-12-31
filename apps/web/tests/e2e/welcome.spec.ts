import { expect, test } from '@playwright/test'
import { newcomerApi } from '../../layers/onboarding/tests/support/onboarding-api'
import { stubApi } from './support'

// The first minute, on a phone and in both languages: taps, then the same from one sentence.
for (const { name, prefix, dir } of [
  { name: 'Arabic', prefix: '', dir: 'rtl' },
  { name: 'English', prefix: '/en', dir: 'ltr' },
]) {
  test(`in ${name}: a newcomer answers with taps`, async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 })
    const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
    const api = newcomerApi()
    await stubApi(page, api)

    await page.goto(`${prefix}/app`)
    await expect(page).toHaveURL(new RegExp(`${prefix}/app/welcome$`))
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await expect(page.getByTestId('claude-box')).toBeVisible()
    expect(await overflow()).toBe(0)
    await page.getByTestId('purpose-freelance').click()
    for (const kind of ['cash', 'bank', 'foreign']) await page.getByTestId(`account-${kind}`).click()
    expect(await overflow()).toBe(0)
    await page.getByTestId('next').click()
    await page.getByTestId('currency-EGP').click()
    await page.getByTestId('balance-cash').getByTestId('money-input').fill('١٥٠٠')
    await page.getByTestId('balance-bank-foreign').getByTestId('money-input').fill('600')
    expect(await overflow()).toBe(0)
    await page.keyboard.press('Enter')
    await expect(page.getByTestId('review')).toBeVisible()
    expect(await overflow()).toBe(0)

    // The phone's own way back leads to the question before, and nothing is lost.
    await page.goBack()
    await expect(page.getByTestId('balance-cash').getByTestId('money-input')).toHaveValue('1,500')
    await page.goForward()
    // Another language keeps the answers too.
    await page.getByTestId('switch-locale').click()
    await expect(page.locator('html')).toHaveAttribute('dir', dir === 'rtl' ? 'ltr' : 'rtl')
    await expect(page.getByTestId('review')).toContainText('1,500')
    await page.getByTestId('start').click()

    await expect(page).toHaveURL(/\/app$/)
    expect(api.calls('POST', '/onboarding/complete')[0]!.body).toMatchObject({
      purpose: 'freelance',
      currency: 'EGP',
      accounts: [{ type: 'cash', balance: { amount: 150_000, currency: 'EGP' } }, { type: 'bank', currency: 'EGP' }, { type: 'bank', balance: { amount: 60_000, currency: 'USD' } }],
    })
  })
}

test('one sentence fills everything in, after the agreement', async ({ page }) => {
  const api = newcomerApi()
  await stubApi(page, api)
  await page.goto('/en/app/welcome')
  await page.getByTestId('claude-text').fill("I'm a freelance designer. 1,500 cash, 24,000 in CIB and 600 dollars.")
  await page.keyboard.press('Enter')
  await expect(page.getByTestId('claude-consent')).toBeVisible()
  expect(api.calls('POST', '/onboarding/interpret')).toHaveLength(0)
  await page.getByTestId('agree').click()
  await expect(page.getByTestId('review')).toContainText('CIB')
  await page.getByTestId('start').click()
  await expect(page).toHaveURL(/\/en\/app$/)
})
