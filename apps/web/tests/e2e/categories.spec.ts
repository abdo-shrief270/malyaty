import { expect, test, type Page } from '@playwright/test'
import * as data from '../../layers/categories/tests/fixtures/categories'
import { CategoriesApi } from '../../layers/categories/tests/support/categories-api'
import { stubApi } from './support'

const { ids } = data
const row = (page: Page, id: string) => page.locator(`[data-category-id="${id}"]`)

for (const { name, prefix, dir, section, inUse } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', section: 'التصنيفات والوسوم', inUse: 'مستخدم' },
  { name: 'English', prefix: '/en', dir: 'ltr', section: 'Categories and tags', inUse: 'is in use' },
]) {
  test(`in ${name}: a category is found, added to, and archived when it cannot be deleted`, async ({ page }) => {
    const api = await stubApi(page, new CategoriesApi())
    api.on('DELETE', '/categories/*', { status: 409, body: { error: { code: 'category_in_use', message: '', details: {} } } })
    await page.goto(`${prefix}/app/settings/profile`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await page.getByTestId('settings-nav').getByRole('link', { name: section }).click()
    await expect(page).toHaveURL(new RegExp(`${prefix}/app/settings/categories/?$`))

    await page.getByTestId(`category-toggle-${ids.home}`).click()
    await page.getByTestId(`add-inside-${ids.home}`).click()
    const dialog = page.locator('dialog[open]')
    await dialog.locator('input[name="name"]').fill('Garden')
    await dialog.getByTestId('icon-toggle').click()
    await dialog.locator('input[value="flower-2"]').check()
    await dialog.locator('input[value="#0B6B45"]').check()
    await dialog.getByTestId('category-save').click()
    await expect(page.getByTestId('categories')).toContainText('Garden')

    await page.getByTestId(`category-edit-${ids.other}`).click()
    await dialog.getByTestId('category-delete').click()
    await dialog.getByTestId('confirm').click()
    await expect(dialog).toContainText(inUse)
    await dialog.getByTestId('confirm').click()
    await expect(row(page, ids.other)).toHaveCount(0)

    await page.getByTestId('tab-tags').click()
    await expect(page).toHaveURL(new RegExp(`${prefix}/app/settings/categories/tags/?$`))
    await expect(page.getByTestId('tab-tags')).toHaveAttribute('aria-current', 'page')
    await expect(page.getByTestId('tags').locator('[data-tag-id]')).toHaveCount(data.tags.length)
  })
}

test('the order can be changed with the keyboard alone', async ({ page }) => {
  const api = await stubApi(page, new CategoriesApi())
  await page.goto('/en/app/settings/categories')
  await page.getByTestId('order-start').click()
  await page.getByRole('button', { name: 'Move Other expenses up' }).focus()
  for (let i = 0; i < 3; i++) await page.keyboard.press('Enter')
  await expect(page.getByTestId('categories').locator('[data-category-id]').first()).toHaveAttribute('data-category-id', ids.other)
  await expect(page.getByRole('button', { name: 'Move Other expenses down' })).toBeFocused()
  await expect.poll(() => api.calls('POST', '/categories/reorder').at(-1)?.body).toEqual({ ids: [ids.other, ids.food, ids.home, ids.oldHobby, ids.fees] })
})

test('the keyboard stays near a row that goes away', async ({ page }) => {
  const api = await stubApi(page, new CategoriesApi())
  await page.goto('/en/app/settings/categories')
  const dialog = page.locator('dialog[open]')
  await page.getByTestId(`category-edit-${ids.home}`).press('Enter')
  await dialog.getByTestId('category-archive').press('Enter')
  await dialog.getByTestId('confirm').press('Enter')
  await expect(row(page, ids.home)).toHaveCount(0)
  await expect(page.getByTestId(`category-toggle-${ids.fees}`)).toBeFocused()

  await page.getByTestId('show-archived').press('Enter')
  await page.getByTestId(`category-restore-${ids.home}`).press('Enter')
  await expect(page.getByTestId(`category-restore-${ids.home}`)).toHaveCount(0)
  // It stays as the heading of what is archived inside it.
  await expect(page.getByTestId(`category-edit-${ids.home}`)).toBeFocused()

  // Removed without an answer: the list knows it, and the question is closed by hand.
  await page.getByTestId('tab-tags').click()
  api.on('DELETE', '/tags/*', (_request, [id]) => {
    api.tags = api.tags.filter((tag) => tag.id !== id)
    return { status: 502, body: {} }
  })
  await page.getByTestId(`tag-delete-${ids.eid}`).press('Enter')
  await dialog.getByTestId('confirm').press('Enter')
  await expect(page.locator(`[data-tag-id="${ids.eid}"]`)).toHaveCount(0)
  await expect(page.getByTestId(`tag-rename-${ids.work}`)).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)
  await expect(page.getByTestId(`tag-rename-${ids.work}`)).toBeFocused()
})

for (const path of ['/app/settings/categories', '/app/settings/categories/tags']) {
  test(`nothing of ${path} is wider than a phone`, async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 })
    await stubApi(page, new CategoriesApi())
    for (const prefix of ['', '/en']) {
      await page.goto(`${prefix}${path}`, { waitUntil: 'networkidle' })
      expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBe(0)
      if (path.endsWith('tags')) continue
      await page.getByTestId('order-start').click()
      await page.getByTestId(`category-toggle-${ids.food}`).click()
      expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBe(0)
    }
  })
}
