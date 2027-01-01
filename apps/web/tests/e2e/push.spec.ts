import { expect, test } from '@playwright/test'
import { ids } from '../../layers/notifications/tests/fixtures/notifications'
import { NotificationsApi } from '../../layers/notifications/tests/support/notifications-api'
import * as scheduled from '../../layers/scheduled/tests/fixtures/scheduled'
import * as shell from '../fixtures/data'
import { stubApi } from './support'

// The small headless browser that Playwright takes by itself shows no notifications, the whole one does. `playwright install
// chromium` brings both. A file of its own, because a browser is chosen for a whole file.
test.use({ channel: 'chromium', serviceWorkers: 'allow', permissions: ['notifications'] })

test.beforeEach(({ page }) => page.clock.setFixedTime(new Date(`${scheduled.today}T09:00:00Z`)))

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
