import { mockNuxtImport } from '@nuxt/test-utils/runtime'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { go, holdAnswers, loseAnswers, onFixtureDay, openPage, toShop } from '../../transactions/tests/support/view'
import * as data from './fixtures/notifications'
import { NotificationsApi } from './support/notifications-api'

// What somebody is told about, how and when. A change is saved at once.
const { hardNavigate } = vi.hoisted(() => ({ hardNavigate: vi.fn() }))
mockNuxtImport('hardNavigate', () => hardNavigate)
isolateTests()
beforeEach(onFixtureDay)

const path = '/en/app/settings/notifications'
type View = Awaited<ReturnType<typeof openPage>>
const box = (view: View, name: string) => view.wrapper.get(`input[name="${name}"]`).element as HTMLInputElement
const tick = async (view: View, name: string) => {
  box(view, name).click()
  await settle()
}
const saved = (api: NotificationsApi) => api.calls('PUT', '/notification-preferences').map(({ body }) => body)

describe('the settings', () => {
  it('has every group with its two ticks, when, and the summaries', async () => {
    const view = await openPage(path, new NotificationsApi())
    expect(view.wrapper.findAll('[data-group]').map((row) => row.attributes('data-group'))).toEqual(data.preferences().groups.map(({ key }) => key))
    expect([box(view, 'scheduled_due.push').checked, box(view, 'scheduled_due.email').checked, box(view, 'scheduled_posted.push').checked]).toEqual([true, true, false])
    // What a screen reader says of a box: the row, then the column.
    const names = box(view, 'dues.email').getAttribute('aria-labelledby')!.split(' ').map((id) => document.getElementById(id)!.textContent)
    expect(names).toEqual([expect.stringContaining('Money owed'), 'Email'])
    expect(view.wrapper.text()).toContain('Between 9:00 in the morning and 9:00 in the evening')
    expect((view.wrapper.get('select[name="days_before"]').element as HTMLSelectElement).value).toBe('1')
    expect(view.get('digest-weekly').get('[role="switch"]').attributes('aria-checked')).toBe('true')
    expect(view.wrapper.get('[data-settings-key="notifications"]').attributes('aria-current')).toBe('page')
  })

  it('is in Arabic', async () => {
    const view = await openPage('/app/settings/notifications', new NotificationsApi())
    expect(view.wrapper.text()).toContain('بين 9:00 صباحًا و9:00 مساءً')
    expect(view.wrapper.get('select[name="days_before"]').text()).toContain('قبل يومين')
  })

  it('sends only what changes, at once', async () => {
    const api = new NotificationsApi()
    const view = await openPage(path, api)
    await tick(view, 'dues.email')
    await view.wrapper.get('select[name="days_before"]').setValue('3')
    await view.get('digest-monthly').get('[role="switch"]').trigger('click')
    await settle()
    expect(saved(api)).toEqual([{ groups: [{ key: 'dues', email: true }] }, { days_before: 3 }, { digests: { monthly: true } }])
    expect(box(view, 'dues.email').checked).toBe(true)
  })

  it('goes back with a message when it is refused', async () => {
    const api = new NotificationsApi()
    const view = await openPage(path, api)
    api.on('PUT', '/notification-preferences', fail(403, 'forbidden'))
    await tick(view, 'dues.push')
    await view.wrapper.get('select[name="days_before"]').setValue('7')
    await settle()
    expect(box(view, 'dues.push').checked).toBe(true)
    expect((view.wrapper.get('select[name="days_before"]').element as HTMLSelectElement).value).toBe('1')
    expect(view.toasts()).toContain('API message for forbidden')
  })

  it('leaves it to the shell to say that support may not change it', async () => {
    const api = new NotificationsApi()
    const view = await openPage(path, api)
    api.on('PUT', '/notification-preferences', fail(403, 'impersonation_forbidden'))
    await tick(view, 'dues.push')
    expect(box(view, 'dues.push').checked).toBe(true)
    expect(view.toasts().match(/not allowed while support/g)).toHaveLength(1)
  })

  it('keeps two fast changes, whatever comes back between them', async () => {
    const api = new NotificationsApi()
    const view = await openPage(path, api)
    const held = holdAnswers('PUT', '/notification-preferences')
    await tick(view, 'dues.email')
    await tick(view, 'dues.push')
    await tick(view, 'invoices.push')
    // One after the other.
    expect(saved(api)).toHaveLength(1)
    const now = () => ['dues.email', 'dues.push', 'invoices.push'].map((name) => box(view, name).checked)
    for (let answers = 0; answers < 3; answers++) {
      expect(now()).toEqual([true, false, false])
      await held.release()
    }
    held.stop()
    expect(now()).toEqual([true, false, false])
    expect(api.preferences[shell.ids.personal]!.groups.find(({ key }) => key === 'dues')).toMatchObject({ push: false, email: true })
  })

  it('takes only the refused one back', async () => {
    const api = new NotificationsApi()
    const view = await openPage(path, api)
    const answer = new NotificationsApi()
    api.on('PUT', '/notification-preferences', (request) => {
      if ((request.body as { days_before?: number }).days_before) return fail(422, 'validation_failed', { fields: { days_before: ['No.'] } })
      return answer.handle('PUT', '/api/v1/notification-preferences', request.headers, JSON.stringify(request.body))
    })
    const held = holdAnswers('PUT', '/notification-preferences')
    await view.wrapper.get('select[name="days_before"]').setValue('7')
    await tick(view, 'dues.email')
    await held.release()
    await held.release()
    held.stop()
    expect((view.wrapper.get('select[name="days_before"]').element as HTMLSelectElement).value).toBe('1')
    expect(box(view, 'dues.email').checked).toBe(true)
  })

  it('asks what is so when the answer got lost', async () => {
    const api = new NotificationsApi()
    const view = await openPage(path, api)
    const lost = loseAnswers('PUT', '/notification-preferences')
    await tick(view, 'dues.email')
    lost.stop()
    expect(box(view, 'dues.email').checked).toBe(true)
    expect(view.toasts()).toContain('may not be saved')
  })

  it('leads to confirming the address', async () => {
    const api = new NotificationsApi()
    api.preferences[shell.ids.personal] = { ...data.preferences(), email: { is_verified: false } }
    const view = await openPage(path, api)
    expect(view.text('email-unverified')).toContain('No email goes out until you confirm your address.')
    expect(view.get('email-unverified').get('a').attributes('href')).toBe('/en/auth/verify-email')
  })

  it('has the choices of the workspace that is open, and says which', async () => {
    const api = new NotificationsApi()
    api.preferences[shell.ids.shop] = { ...data.preferences(), days_before: 7 }
    const view = await openPage(path, api)
    expect(view.text('preferences')).toContain('Home')
    const held = holdAnswers('PUT', '/notification-preferences')
    await tick(view, 'dues.email')
    await toShop()
    await held.release()
    held.stop()
    await go(path)
    expect(view.text('preferences')).toContain('Al Noor Shop')
    expect(box(view, 'dues.email').checked).toBe(false)
    expect((view.wrapper.get('select[name="days_before"]').element as HTMLSelectElement).value).toBe('7')
    expect(api.calls('PUT', '/notification-preferences').map((call) => call.headers['x-workspace-id'])).toEqual([shell.ids.personal])
  })

  it('can be tried again', async () => {
    const api = new NotificationsApi()
    api.on('GET', '/notification-preferences', fail(503, 'server_error'))
    const view = await openPage(path, api)
    api.on('GET', '/notification-preferences', { body: { data: data.preferences() } })
    await view.retry()
    expect(view.has('preferences')).toBe(true)
  })

  it('has only the devices without a workspace', async () => {
    const api = new NotificationsApi()
    api.workspaces = []
    const view = await openPage(path, api)
    expect(view.path()).toBe(path)
    expect(view.has('preferences')).toBe(false)
    expect(view.has('push-devices')).toBe(true)
    expect(api.calls('GET', '/notification-preferences')).toHaveLength(0)
  })
})
