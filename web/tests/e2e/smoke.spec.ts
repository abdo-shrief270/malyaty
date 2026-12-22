import { expect, test } from '@playwright/test'
import { stubApi } from './support'

test('the Arabic home page is right-to-left', async ({ page }) => {
  await page.goto('/')
  await expect(page.locator('html')).toHaveAttribute('dir', 'rtl')
  await expect(page.locator('html')).toHaveAttribute('lang', 'ar')
  await expect(page.getByTestId('app-name')).toHaveText('ماليّاتي')
})

test('the English home page is left-to-right', async ({ page }) => {
  await page.goto('/en')
  await expect(page.locator('html')).toHaveAttribute('dir', 'ltr')
  await expect(page.getByTestId('app-name')).toHaveText('Malyaty')
})

test('switching language keeps the page', async ({ page }) => {
  await page.goto('/')
  await page.getByTestId('switch-locale').click()
  await expect(page).toHaveURL(/\/en\/?$/)
  await expect(page.getByTestId('app-name')).toHaveText('Malyaty')
})

test('the product shell opens under /app', async ({ page }) => {
  await stubApi(page)
  await page.goto('/')
  await page.getByTestId('open-app').click()
  await expect(page).toHaveURL(/\/app\/?$/)
  await expect(page.getByTestId('app-nav')).toBeVisible()
})
