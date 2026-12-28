import { expect, test } from '@playwright/test'
import { FakeApi, stubApi } from './support'

test('the Arabic home page is right-to-left', async ({ page }) => {
  await page.goto('/')
  await expect(page.locator('html')).toHaveAttribute('dir', 'rtl')
  await expect(page.locator('html')).toHaveAttribute('lang', 'ar')
  await expect(page.getByTestId('shell-title')).toHaveText('ماليّاتي')
})

test('the English home page is left-to-right', async ({ page }) => {
  await page.goto('/en')
  await expect(page.locator('html')).toHaveAttribute('dir', 'ltr')
  await expect(page.getByTestId('shell-title')).toHaveText('Malyaty')
})

test('switching language keeps the page', async ({ page }) => {
  await page.goto('/')
  await page.getByTestId('switch-locale').click()
  await expect(page).toHaveURL(/\/en\/?$/)
  await expect(page.getByTestId('shell-title')).toHaveText('Malyaty')
})

test('the product shell opens under /app', async ({ page }) => {
  await stubApi(page)
  await page.goto('/')
  await page.getByTestId('open-app').click()
  await expect(page).toHaveURL(/\/app\/?$/)
  await expect(page.getByTestId('app-nav')).toBeVisible()
})

test('the public pages lead to each other and to an account', async ({ page }) => {
  await stubApi(page, new FakeApi(null))
  await page.goto('/en')
  await page.getByTestId('footer-privacy').click()
  await expect(page.getByTestId('legal-title')).toHaveText('Privacy policy')
  await page.getByTestId('switch-locale').click()
  await expect(page).toHaveURL(/\/privacy\/?$/)
  await expect(page.locator('html')).toHaveAttribute('dir', 'rtl')
  await page.goto('/en')
  await page.getByTestId('start').click()
  await expect(page.getByTestId('register-form')).toBeVisible()
})

test('search engines find the public pages', async ({ request }) => {
  expect(await (await request.get('/robots.txt')).text()).toContain('Disallow: /app')
  const sitemap = await (await request.get('/sitemap.xml')).text()
  for (const path of ['/privacy', '/en/privacy', '/en/support']) expect(sitemap).toContain(`${path}</loc>`)
})
