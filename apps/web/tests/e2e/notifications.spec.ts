import { expect, test, type Page } from '@playwright/test'
import * as data from '../../layers/notifications/tests/fixtures/notifications'
import { NotificationsApi } from '../../layers/notifications/tests/support/notifications-api'
import * as scheduled from '../../layers/scheduled/tests/fixtures/scheduled'
import * as shell from '../fixtures/data'
import { stubApi } from './support'

const { ids } = data
const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
const row = (page: Page, id: string) => page.locator(`[data-notification-id="${id}"]`)

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${scheduled.today}T09:00:00Z`)))

for (const { name, prefix, dir, title, rent, item } of [
  { name: 'Arabic', prefix: '', dir: 'rtl', title: 'الإشعارات', rent: 'الإيجار مستحق اليوم', item: 'Rent' },
  { name: 'English', prefix: '/en', dir: 'ltr', title: 'Notifications', rent: 'Rent is due today', item: 'Rent' },
]) {
  test(`in ${name}: from the bell to what is due, and what somebody is told about`, async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 780 })
    const api = await stubApi(page, new NotificationsApi())
    await page.goto(`${prefix}/app`)
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await expect(page.getByTestId('bell-count')).toHaveText('2')
    expect(await overflow(page)).toBe(0)
    await page.getByTestId('bell').click()
    await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible()
    await expect(row(page, ids.rent)).toContainText(rent)
    expect(await overflow(page)).toBe(0)
    await row(page, ids.rent).click()
    await expect(page.getByRole('heading', { level: 1, name: item })).toBeVisible()
    await expect(page.getByTestId('bell-count')).toHaveText('1')

    await page.goBack()
    await page.getByTestId('read-all').click()
    await expect(page.getByTestId('bell-count')).toHaveCount(0)
    await page.getByTestId('to-preferences').click()
    await page.locator('input[name="dues.email"]').check()
    await page.locator('select[name="days_before"]').selectOption('3')
    await expect.poll(() => api.calls('PUT', '/notification-preferences').map(({ body }) => body)).toEqual([{ groups: [{ key: 'dues', email: true }] }, { days_before: 3 }])
    await page.reload()
    await expect(page.locator('input[name="dues.email"]')).toBeChecked()
    expect(await overflow(page)).toBe(0)
  })
}

// The API puts marks that nobody sees (U+2068, U+2069) around a name in the other script.
for (const { prefix, name, rest, way } of [
  { prefix: '/en', name: 'الإيجار', rest: ' is due today', way: 'name first from the left' },
  { prefix: '', name: 'Internet', rest: ' مستحق اليوم', way: 'name first from the right' },
]) {
  test(`a sentence that begins with a name in the other script keeps its order: ${way}`, async ({ page }) => {
    const api = new NotificationsApi()
    const text = `\u2068${name}\u2069${rest}`
    api.told[shell.ids.personal] = (language) => data.notifications(language).map((item) => ({ ...item, title: text, body: text, target: item.id === ids.rent ? null : item.target }))
    await stubApi(page, api)
    await page.goto(`${prefix}/app/notifications`)
    const texts = page.getByText(text, { exact: true })
    await expect(texts.first()).toBeVisible()
    const nameIsLeft = await texts.evaluateAll((all, length) => all.map((element) => {
      const leftOf = (from: number, to: number) => {
        const range = document.createRange()
        range.setStart(element.firstChild!, from)
        range.setEnd(element.firstChild!, to)
        return range.getBoundingClientRect().left
      }
      return leftOf(1, length + 1) < leftOf(length + 3, element.textContent!.length)
    }), name.length)
    expect(nameIsLeft.length).toBeGreaterThan(3)
    expect(new Set(nameIsLeft)).toEqual(new Set([prefix === '/en']))
  })
}

test.describe('with the service worker', () => {
  test.use({ serviceWorkers: 'allow', permissions: ['notifications'] })

  const message = { id: ids.rent, workspace_id: shell.ids.shop, title: 'Rent is due today', body: 'Open it when you have paid it', lang: 'en', target: { kind: 'scheduled_item', id: scheduled.ids.rent } }

  test('a push is shown, and a tap leads the open app to its workspace', async ({ page, context }) => {
    await stubApi(page, new NotificationsApi())
    await page.goto('/en/app/accounts')
    await expect(page.getByTestId('current-workspace')).toHaveText('Home')
    await page.waitForFunction(() => navigator.serviceWorker.controller !== null)
    const worker = context.serviceWorkers()[0] ?? (await context.waitForEvent('serviceworker'))
    const shown = await worker.evaluate(async (text) => {
      const scope = globalThis as unknown as { dispatchEvent: (event: Event) => void; registration: ServiceWorkerRegistration } & Record<string, new (type: string, init: object) => Event>
      // Only a real tap may bring a window to the front.
      ;(scope.WindowClient as unknown as { prototype: WindowClient }).prototype.focus = async function () {
        return this
      }
      const wait = () => new Promise((resolve) => setTimeout(resolve, 300))
      scope.dispatchEvent(new scope.PushEvent!('push', { data: text }))
      await wait()
      const [notification] = await scope.registration.getNotifications()
      scope.dispatchEvent(new scope.NotificationEvent!('notificationclick', { notification }))
      await wait()
      return { title: notification!.title, body: notification!.body, dir: notification!.dir, left: (await scope.registration.getNotifications()).length }
    }, JSON.stringify(message))
    expect(shown).toEqual({ title: message.title, body: message.body, dir: 'ltr', left: 0 })
    await expect(page).toHaveURL(new RegExp(`/en/app/scheduled/${scheduled.ids.rent}$`))
    await expect(page.getByTestId('current-workspace')).toHaveText('Al Noor Shop')
    // Nothing of it stays on the device.
    expect(await page.evaluate(() => caches.keys())).toEqual([])
  })
})
