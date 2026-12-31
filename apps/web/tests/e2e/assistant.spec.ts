import { expect, test } from '@playwright/test'
import { AssistantApi } from '../../layers/assistant/tests/support/assistant-api'
import { stubApi } from './support'

// From the box on the home page to something saved, on a phone and in both languages.
for (const { name, prefix, dir, words } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', words: 'دفعت 500 للإنترنت' },
  { name: 'English', prefix: '/en', dir: 'ltr', words: 'I paid 500 for internet' },
]) {
  test(`in ${name}: a sentence becomes an expense with one tap`, async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 })
    const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
    const api = new AssistantApi({})
    await stubApi(page, api)

    await page.goto(`${prefix}/app`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await page.getByTestId('claude-text').fill(words)
    await page.getByTestId('claude-send').click()
    await expect(page.getByTestId('claude-consent')).toBeVisible()
    expect(await overflow()).toBe(0)
    await page.getByTestId('agree').click()
    await expect(page.getByTestId('card')).toBeVisible()
    expect(await overflow()).toBe(0)
    expect(api.requests.some((request) => request.path.endsWith('/confirm'))).toBe(false)
    await page.getByTestId('card-confirm').click()
    await expect(page.getByTestId('card-done')).toBeVisible()

    // The box stays at the bottom of the screen, and a long chat scrolls under it.
    await page.getByTestId('claude-text').fill('How much for food?')
    await page.keyboard.press('Enter')
    await expect(page.getByTestId('figure')).toBeInViewport()
    await expect(page.getByTestId('claude-box')).toBeInViewport({ ratio: 1 })
    expect(await overflow()).toBe(0)

    // Another page and back: the same chat.
    await page.getByTestId('card-open').click()
    await expect(page).toHaveURL(/\/app\/transactions\/\w+$/)
    await page.goBack()
    await expect(page.getByTestId('card-done')).toBeVisible()
  })
}
