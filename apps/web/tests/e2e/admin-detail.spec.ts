import { expect, test, type Locator, type Page } from '@playwright/test'
import * as admin from '../../layers/admin/tests/fixtures/admin'
import { AdminApi } from '../../layers/admin/tests/support/admin-api'
import { AdminFeedbackApi } from '../../layers/feedback/tests/support/feedback-api'
import * as feedback from '../../layers/feedback/tests/fixtures/feedback'
import { ids as projectIds } from '../../layers/projects/tests/fixtures/projects'
import { TimeApi } from '../../layers/time_tracking/tests/support/time-api'
import { emptyCapabilities, ids } from '../fixtures/data'
import { stubApi } from './support'

// Stopping a feature for everybody, more than the plan for one workspace, the note about a user, and what people see
// while a feature is paused.

const workspace = `/admin/workspaces/${admin.ids.shop}`
const user = `/admin/users/${admin.ids.sara}`
/** Without the invisible marks around names and amounts. */
const plainText = async (place: Locator): Promise<string> => ((await place.textContent()) ?? '').replace(/[\u2068\u2069]/g, '')
const fits = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

for (const { name, prefix, words } of [
  {
    name: 'Arabic',
    prefix: '',
    words: { paused: 'متوقفة عند الجميع', given: '20 من الباقة و150 أعطيتها أنت', only: 'رسائل Omar Hassan فقط', note: 'حُفظت الملاحظة', page: 'ميزة تتبّع الوقت متوقفة مؤقتًا', typed: 'ما كتبته ما زال هنا' },
  },
  {
    name: 'English',
    prefix: '/en',
    words: { paused: 'Paused for everyone', given: '20 from the plan and 150 you gave', only: 'Only messages from Omar Hassan', note: 'Note saved.', page: 'Time tracking is paused for now', typed: 'What you typed is still here' },
  },
]) {
  test.describe(`in ${name}`, () => {
    test('a feature is paused with words of our own and turned on again', async ({ page }) => {
      const api = new AdminApi()
      api.modules = admin.modules
      await stubApi(page, api)
      await page.goto(`${prefix}/admin/modules`)
      const toggle = page.getByTestId('switch-budgets').getByRole('switch')
      await toggle.click()
      const dialog = page.getByTestId('pause-dialog')
      await dialog.locator('[name="message-en"]').fill('Back in an hour.')
      // Escape must not take the words away.
      await page.keyboard.press('Escape')
      await page.getByTestId('unsaved').getByTestId('cancel').click()
      await expect(dialog.locator('[name="message-en"]')).toHaveValue('Back in an hour.')
      await dialog.getByTestId('confirm').click()
      await expect(dialog).toBeHidden()
      await expect(toggle).toHaveAttribute('aria-checked', 'false')
      await expect(page.locator('[data-module="budgets"]')).toContainText(words.paused)
      await expect(page.locator('[data-paused="budgets"]')).toContainText('Back in an hour.')
      await toggle.click()
      await expect(toggle).toHaveAttribute('aria-checked', 'true')
      await expect(page.locator('[data-paused="budgets"]')).toHaveCount(0)
    })

    test('a workspace close to a limit is given more, and it is taken back', async ({ page }) => {
      const api = new AdminApi()
      await stubApi(page, api)
      await page.goto(`${prefix}/admin`)
      await page.locator('[data-item="limits"] a').click()
      await expect(page).toHaveURL(/near_limit=true/)
      await page.locator(`[data-workspace-id="${admin.ids.shop}"]`).click()
      await page.getByTestId('give-more').click()
      const form = page.getByTestId('give')
      await expect(form.locator('[name="metric"]')).toBeFocused()
      await form.locator('[name="amount"]').fill('150')
      await form.locator('[name="reason"]').fill('Tried the chat for us')
      await form.getByTestId('give-it').click()
      const row = page.locator('[data-metric="ai_credits"]')
      await expect.poll(() => plainText(row)).toContain(words.given)
      await expect(page.getByTestId('give-more')).toBeFocused()
      await page.getByTestId('take-ai_credits').click()
      await page.locator('dialog[open]').getByTestId('confirm').click()
      await expect(row.getByTestId('given')).toHaveCount(0)
    })

    test('a note is kept about a user, and their messages are one press away', async ({ page }) => {
      const api = new AdminFeedbackApi()
      const omar = feedback.messages[0]!.user!
      api.users = [{ ...admin.sara, ...omar }]
      await stubApi(page, api)
      await page.goto(`${prefix}/admin/users/${omar.id}`)
      await page.getByTestId('support-note').locator('textarea').fill('Mostly here for invoices.')
      await page.getByTestId('save-note').click()
      await expect(page.getByTestId('toasts')).toContainText(words.note)
      await page.getByTestId('messages-tile').getByRole('link').click()
      await expect.poll(() => plainText(page.getByTestId('one-sender'))).toContain(words.only)
      await expect(page.locator('[data-feedback-id]')).toHaveCount(1)
      await page.getByTestId('all-senders').click()
      await expect(page.locator('[data-feedback-id]')).toHaveCount(5)
    })

    test('people read what we wrote on the page of a paused feature, and keep what they typed', async ({ page }) => {
      const api = new TimeApi()
      await stubApi(page, api)
      await page.goto(`${prefix}/app/time?project=${projectIds.website}`)
      await page.locator('[name="note"]').first().fill('Logo drafts')
      const capabilities = api.capabilities[ids.personal]!
      api.capabilities[ids.personal] = { ...capabilities, modules: { ...capabilities.modules, time_tracking: { state: 'unavailable', reason: 'paused', message: 'We are fixing the timer. Your time is safe.' } } }
      api.on('POST', '/time-entries', { status: 503, body: { error: { code: 'module_paused', message: 'We are fixing the timer.', details: { module: 'time_tracking', message: 'We are fixing the timer.' } } } })
      await page.locator('[name="hours"]').first().fill('2')
      await page.getByTestId('time-save').click()
      await expect(page.getByTestId('paused-notice')).toContainText(words.typed)
      await expect(page.locator('[name="note"]').first()).toHaveValue('Logo drafts')
      await page.goto(`${prefix}/app/time`)
      await expect(page.getByTestId('page-title')).toHaveText(words.page)
      await expect(page.getByTestId('paused-message')).toHaveText('We are fixing the timer. Your time is safe.')
      await page.getByTestId('paused-home').click()
      await expect(page).toHaveURL(new RegExp(`${prefix}/app/?$`))
      await expect(page.getByTestId('paused-page')).toHaveCount(0)
    })
  })
}

test('the new parts are no wider than a phone', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  const api = new AdminApi()
  api.modules = admin.modules
  api.adminWorkspaces = [{ ...admin.shop, modules: admin.workspaceModules }]
  api.capabilities[ids.personal] = { ...emptyCapabilities, modules: { time_tracking: { state: 'unavailable', reason: 'paused' } } }
  await stubApi(page, api)
  for (const prefix of ['', '/en']) {
    await page.goto(`${prefix}/admin/modules`)
    await page.locator('[data-module="budgets"] summary').click()
    expect(await fits(page)).toBe(0)
    await page.getByTestId('switch-budgets').getByRole('switch').click()
    await expect(page.getByTestId('pause-dialog')).toBeVisible()
    expect(await fits(page)).toBe(0)
    await page.goto(`${prefix}${workspace}`)
    await page.getByTestId('give-more').click()
    await page.getByTestId('give').locator('[name="metric"]').selectOption('storage_bytes')
    expect(await fits(page)).toBe(0)
    await page.goto(`${prefix}${user}`)
    await expect(page.getByTestId('support-note')).toBeVisible()
    expect(await fits(page)).toBe(0)
    await page.goto(`${prefix}/app/time`)
    await expect(page.getByTestId('paused-page')).toBeVisible()
    expect(await fits(page)).toBe(0)
  }
})
