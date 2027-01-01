import { expect, test, type Page } from '@playwright/test'
import { AdminAiApi } from '../../layers/ai/tests/support/admin-ai-api'
import { AssistantApi } from '../../layers/assistant/tests/support/assistant-api'
import * as data from '../../layers/feedback/tests/fixtures/feedback'
import { AdminFeedbackApi, withFeedback } from '../../layers/feedback/tests/support/feedback-api'
import { impersonation } from '../fixtures/data'
import { FakeApi, stubApi } from './support'

const phone = { width: 390, height: 844 }
const fits = (page: Page) => expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBe(0)

for (const { name, prefix, dir } of [
  { name: 'Arabic', prefix: '', dir: 'rtl' },
  { name: 'English', prefix: '/en', dir: 'ltr' },
]) {
  test(`in ${name}: somebody writes to us from the settings and votes`, async ({ page }) => {
    const api = withFeedback(new FakeApi())
    await stubApi(page, api)
    await page.goto(`${prefix}/app/settings/security`)
    await page.locator('[data-settings-key="feedback"]').click()
    await expect(page.locator('html')).toHaveAttribute('dir', dir)
    await expect(page.getByTestId('goes-along')).toContainText('/app/settings/security')
    await page.setViewportSize(phone)
    await page.locator('[data-choice="bug"]').click()
    await page.locator('input[name="title"]').fill('It is slow')
    await page.getByTestId('send').click()
    await expect(page.getByTestId('mine')).toContainText('It is slow')
    expect(api.calls('POST', '/feedback')[0]!.body).toMatchObject({ kind: 'bug', title: 'It is slow', page: '/app/settings/security' })
    const idea = page.locator(`[data-idea-id="${data.ids.bank}"]`)
    await idea.getByTestId('vote').click()
    await expect(idea.getByTestId('vote')).toContainText('32')
    await fits(page)
  })

  test(`in ${name}: an admin finds a message, answers it and shows an idea`, async ({ page }) => {
    const api = new AdminFeedbackApi()
    await stubApi(page, api)
    await page.goto(`${prefix}/admin/feedback`)
    await page.setViewportSize(phone)
    await expect(page.locator('[data-feedback-id]')).toHaveCount(data.messages.length)
    await fits(page)
    await page.locator('[data-chip="planned"]').click()
    await expect(page).toHaveURL(/\?status=planned$/)
    await expect(page.locator('[data-feedback-id]')).toHaveCount(1)
    await page.locator('[data-chip="all"]').first().click()
    await page.locator(`[data-feedback-id="${data.ids.pdf}"]`).click()
    await expect(page.getByTestId('message-body')).toContainText('<b>nothing</b>')
    await page.getByTestId('answer-form').locator('textarea').fill('Fixed.')
    await page.getByTestId('send-answer').click()
    await expect.poll(() => api.calls('POST', `/admin/feedback/${data.ids.pdf}/answer`)[0]?.body).toEqual({ answer: 'Fixed.' })
    await fits(page)
  })

  test(`in ${name}: an admin looks at another month and switches Claude off`, async ({ page }) => {
    await page.clock.setFixedTime(new Date('2026-12-31T15:00:00Z'))
    const api = new AdminAiApi()
    api.recent = false
    await stubApi(page, api)
    await page.setViewportSize(phone)
    await page.goto(`${prefix}/admin/ai`)
    await expect(page.getByTestId('ai-total')).toContainText('$41.80')
    await fits(page)
    await page.getByTestId('month-before').click()
    await expect(page).toHaveURL(/\?month=2026-11$/)
    await expect(page.getByTestId('ai-total')).toContainText('$0.00')
    await page.getByTestId('month-after').click()
    await expect(page.getByTestId('ai-total')).toContainText('$41.80')
    await page.getByTestId('ai-switch').click()
    expect(api.calls('PATCH', '/admin/ai/settings')).toHaveLength(0)
    await page.locator('dialog[open] [data-testid="confirm"]').click()
    await page.getByTestId('second-factor-form').locator('input[name="code"]').fill('123456')
    await page.getByTestId('second-factor-submit').click()
    await expect(page.getByTestId('ai-paused')).toBeVisible()
    expect(api.settings.is_enabled).toBe(false)
    await fits(page)
  })

  test(`in ${name}: while Claude rests, people are told and add by hand`, async ({ page }) => {
    await page.setViewportSize(phone)
    await stubApi(page, new AssistantApi({ is_paused: true }))
    await page.goto(`${prefix}/app`)
    await expect(page.getByTestId('claude-paused')).toBeVisible()
    await expect(page.getByTestId('claude-box')).toHaveCount(0)
    await expect(page.getByTestId('insight-paused')).toBeVisible()
    await expect(page.getByTestId('insight-ask')).toHaveCount(0)
    await page.goto(`${prefix}/app/assistant`)
    await page.getByTestId('claude-paused').getByRole('link').click()
    await expect(page).toHaveURL(/\/app\/transactions\/new$/)
    await fits(page)
  })
}

test('an admin who acts as somebody cannot agree for them', async ({ page }) => {
  const api = new AssistantApi({})
  api.headers = { 'X-Impersonation': 'active', 'X-Impersonation-Expires-At': impersonation.expires_at }
  await page.clock.setFixedTime(new Date('2026-12-31T15:00:00Z'))
  await page.setViewportSize(phone)
  await stubApi(page, api)
  await page.goto('/en/app/assistant')
  await expect(page.getByTestId('claude-support')).toBeVisible()
  await expect(page.getByTestId('agree')).toHaveCount(0)
  await fits(page)
})

test('the app loads no code of these pages of the panel', async ({ page }) => {
  const scripts: string[] = []
  page.on('response', async (response) => {
    if (response.url().includes('/_nuxt/') && response.url().endsWith('.js')) scripts.push(await response.text())
  })
  await stubApi(page, withFeedback(new FakeApi()))
  await page.goto('/en/app/settings/feedback', { waitUntil: 'networkidle' })
  expect(scripts.length).toBeGreaterThan(0)
  for (const call of ['/admin/ai', '/admin/feedback/']) expect(scripts.filter((script) => script.includes(call))).toHaveLength(0)
})
