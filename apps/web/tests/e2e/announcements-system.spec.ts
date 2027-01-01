import { expect, test, type Page } from '@playwright/test'
import * as news from '../../layers/announcements/tests/fixtures/announcements'
import { AdminAnnouncementsApi, withAnnouncements } from '../../layers/announcements/tests/support/announcements-api'
import { impersonation } from '../fixtures/data'
import { InvoicingApi } from '../../layers/invoicing/tests/support/invoicing-api'
import * as data from '../../layers/operations/tests/fixtures/operations'
import { OperationsApi } from '../../layers/operations/tests/support/operations-api'
import { stubApi } from './support'

const phone = { width: 390, height: 844 }
const desktop = { width: 1360, height: 900 }
const fits = (page: Page) => expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBe(0)
/** Pictures of every step, when a folder is given. */
const picture = async (page: Page, name: string) => {
  if (!process.env.E2E_PICTURES) return
  await page.evaluate(() => document.fonts.ready)
  await page.screenshot({ path: `${process.env.E2E_PICTURES}/${name}.png`, fullPage: true })
}

test.use({ timezoneId: 'Africa/Cairo' })
test.beforeEach(({ page }) => page.clock.setFixedTime(new Date('2026-12-31T16:12:10Z')))

for (const { name, prefix, tail, text, see } of [
  { name: 'Arabic', prefix: '', tail: 'Ar', text: news.current.text.ar, see: 'شاهدها' },
  { name: 'English', prefix: '/en', tail: '', text: news.current.text.en, see: 'See it' },
]) {
  test(`in ${name}: somebody sees the line, follows it and closes it`, async ({ page }) => {
    const api = withAnnouncements(new InvoicingApi())
    await stubApi(page, api)
    await page.setViewportSize(desktop)
    await page.goto(`${prefix}/app`)
    const line = page.getByTestId('announcement')
    await expect(line).toContainText(text)
    await expect.poll(() => api.calls('POST', `/announcements/${news.ids.invoices}/seen`).length).toBe(1)
    await picture(page, `AppLine${tail}`)
    await page.setViewportSize(phone)
    await fits(page)
    await picture(page, `PhoneAppLine${tail}`)
    await page.emulateMedia({ media: 'print' })
    await expect(line).toBeHidden()
    await page.emulateMedia({ media: null })
    await line.getByRole('link', { name: see }).click()
    await expect(page).toHaveURL(new RegExp(`${prefix}/app/invoices/?$`))
    await expect(line).toContainText(text)
    await page.getByTestId('announcement-close').click()
    await expect(line).toBeEmpty()
    // The line goes at once; the request may still be on its way.
    await expect.poll(() => api.showing.length).toBe(0)
    await page.reload()
    await expect(page.getByTestId('page-title')).toBeVisible()
    await expect(line).toBeEmpty()
  })

  test(`in ${name}: an admin writes one, sees it as people will, and ends another`, async ({ page }) => {
    const api = new AdminAnnouncementsApi()
    await stubApi(page, api)
    await page.setViewportSize(desktop)
    await page.goto(`${prefix}/admin/announcements`)
    await expect(page.locator('[data-announcement-id]')).toHaveCount(4)
    await page.locator('[name="text_ar"]').fill(news.current.text.ar)
    await page.locator('[name="text_en"]').fill(news.current.text.en)
    await page.locator('[name="audience"]').selectOption('freelance')
    await page.locator('[name="opens"]').selectOption('/app/invoices')
    await page.locator('[name="starts_at"]').fill('2027-01-01T09:00')
    await page.locator('[name="ends_at"]').fill('2027-01-08T09:00')
    await expect(page.getByTestId('preview')).toContainText(text)
    await picture(page, `Announcements${tail}`)
    await page.setViewportSize(phone)
    await fits(page)
    await picture(page, `PhoneAnnouncements${tail}`)
    // Enter never publishes.
    await page.locator('[name="ends_at"]').press('Enter')
    expect(api.calls('POST', '/admin/announcements')).toHaveLength(0)
    await page.getByTestId('publish').click()
    await expect(page.locator('[data-announcement-id]')).toHaveCount(5)
    expect(api.calls('POST', '/admin/announcements')[0]!.body).toMatchObject({ starts_at: '2027-01-01T07:00:00.000Z', is_published: true })
    const work = page.locator(`[data-announcement-id="${news.ids.work}"]`)
    await work.getByTestId('end').click()
    await expect(work.getByTestId('end')).toHaveCount(0)
    expect(api.calls('PATCH', `/admin/announcements/${news.ids.work}`)[0]!.body).toEqual({ ends_now: true })
    await work.getByTestId('change').click()
    await expect(page.locator('[name="text_ar"]')).toBeFocused()
    await expect(page.locator('[name="text_ar"]')).toBeInViewport()
    await work.getByTestId('remove').click()
    await picture(page, `PhoneDelete${tail}`)
    await page.locator('dialog[open] [data-testid="confirm"]').click()
    await expect(work).toHaveCount(0)
    await fits(page)
  })

  test(`in ${name}: an admin looks after what failed`, async ({ page }) => {
    const api = new OperationsApi()
    await stubApi(page, api)
    await page.setViewportSize(desktop)
    await page.goto(`${prefix}/admin/system`)
    await expect(page.locator('[data-task-id]')).toHaveCount(2)
    await picture(page, `System${tail}`)
    await page.setViewportSize(phone)
    await fits(page)
    await picture(page, `PhoneSystem${tail}`)
    await page.locator(`[data-task-id="${data.ids.confirmation}"]`).getByTestId('remove').click()
    await page.locator('dialog[open] [data-testid="confirm"]').click()
    await expect(page.locator('[data-task-id]')).toHaveCount(1)
    await expect(page.locator(`[data-task-id="${data.ids.invoice}"]`).getByTestId('retry')).toBeFocused()
    await page.getByTestId('retry-all').click()
    await expect(page.getByTestId('nothing-failed')).toBeVisible()
    api.report = { ...data.broken, failed: { count: 0, oldest_at: null } }
    await page.getByTestId('check-again').click()
    await expect(page.locator('[data-service="queue"][data-state="down"]')).toBeVisible()
    await fits(page)
    await page.setViewportSize(desktop)
    await picture(page, `SystemBroken${tail}`)
  })
}

test('an admin who acts as a user sees the line under the banner, and nothing is sent', async ({ page }) => {
  const api = withAnnouncements(new InvoicingApi())
  api.headers = { 'X-Impersonation': 'active', 'X-Impersonation-Expires-At': impersonation.expires_at }
  await stubApi(page, api)
  await page.setViewportSize(phone)
  await page.goto('/en/app')
  const [banner, line] = [page.getByTestId('impersonation-banner'), page.getByTestId('announcement')]
  await expect(line).toContainText(news.current.text.en)
  await expect(page.getByTestId('announcement-close')).toHaveCount(0)
  const [above, below] = [(await banner.boundingBox())!, (await line.boundingBox())!]
  expect(above.y + above.height).toBeLessThanOrEqual(below.y)
  await picture(page, 'PhoneActing')
  expect(api.requests.filter(({ method, path }) => method === 'POST' && path.startsWith('/announcements'))).toHaveLength(0)
})

test('the app loads no code of these pages of the panel', async ({ page }) => {
  const scripts: string[] = []
  page.on('response', async (response) => {
    if (response.url().includes('/_nuxt/') && response.url().endsWith('.js')) scripts.push(await response.text())
  })
  await stubApi(page, withAnnouncements(new InvoicingApi()))
  await page.goto('/en/app', { waitUntil: 'networkidle' })
  expect(scripts.length).toBeGreaterThan(0)
  for (const call of ['failed-tasks', 'datetime-local']) expect(scripts.filter((script) => script.includes(call))).toHaveLength(0)
})
