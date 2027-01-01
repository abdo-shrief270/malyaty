import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { AdminAllowance, AdminUsage } from '#layers/admin/app/types/admin'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import * as admin from './fixtures/admin'
import { AdminApi } from './support/admin-api'
import { click, confirm, dialog, holdBack, plain, type View } from './support/view'

// More than the plan, for one workspace: giving it, changing it and taking it back.

isolateTests()
beforeEach(() => void vi.useFakeTimers({ now: new Date('2026-12-22T22:30:00Z'), toFake: ['Date'] }))
afterEach(() => void vi.useRealTimers())

const path = `/en/admin/workspaces/${admin.ids.shop}`
const at = (metric: string) => `/admin/workspaces/${admin.ids.shop}/allowances/${metric}`
const given: AdminAllowance = { amount: 150, until: '2027-01-31', reason: 'Tried the chat for us', given_by: admin.session.user, given_at: '2026-12-20T09:00:00Z' }
const withUsage = (changes: Record<string, Partial<AdminUsage>>) => {
  const api = new AdminApi()
  api.adminWorkspaces = [{ ...admin.shop, usage: admin.shop.usage.map((row) => ({ ...row, ...changes[row.metric] })) }, admin.home]
  return api
}
const row = (view: View, metric: string) => view.get('usage').get(`[data-metric="${metric}"]`)
const field = (view: View, name: string) => view.get('give').get(`[name="${name}"]`)
const value = (view: View, name: string) => (field(view, name).element as HTMLInputElement).value
const submit = async (view: View) => {
  await view.get('give').get('form').trigger('submit')
  await settle()
}

describe('giving more than the plan', () => {
  it('offers what the plan limits, and sends what, how much, until when and why', async () => {
    const api = new AdminApi()
    const view = await open(path, api)
    expect(view.find('give').exists()).toBe(false)
    await click(view, 'give-more')
    expect(field(view, 'metric').findAll('option').map((option) => option.text())).toEqual(['Messages to Claude', 'Storage', 'Members'])
    expect(view.get('give').text()).toContain('How many more each month')
    // Already the 23rd in the workspace's timezone.
    expect(field(view, 'until').attributes('min')).toBe('2026-12-23')
    await field(view, 'amount').setValue('١٥٠')
    await field(view, 'until').setValue('2027-01-31')
    await field(view, 'reason').setValue(' Tried the chat for us ')
    await submit(view)
    expect(api.calls('PUT', at('ai_credits'))[0]?.body).toEqual({ amount: 150, until: '2027-01-31', reason: 'Tried the chat for us' })
    expect(view.find('give').exists()).toBe(false)
    expect(plain(row(view, 'ai_credits').text())).toContain('20 from the plan and 150 you gave, until 31 Jan')
    expect(plain(view.get('toasts').text())).toContain('may use 170 now')
    expect(view.get('toasts').text()).not.toContain('not saved')
  })

  it('reads a size in MB or GB, and no day as until it is taken back', async () => {
    const api = new AdminApi()
    const view = await open(path, api)
    await click(view, 'give-more')
    await field(view, 'metric').setValue('storage_bytes')
    await field(view, 'amount').setValue('1.5')
    await field(view, 'unit').setValue('gigabyte')
    await field(view, 'reason').setValue('Scans')
    await submit(view)
    expect(api.calls('PUT', at('storage_bytes'))[0]?.body).toEqual({ amount: 1610612736, until: null, reason: 'Scans' })
    expect(plain(row(view, 'storage_bytes').text())).toContain('150 MB from the plan and 1.5 GB you gave, with no end date')
  })

  it('says what is missing before it asks the API', async () => {
    const api = new AdminApi()
    const view = await open(path, api)
    await click(view, 'give-more')
    await field(view, 'amount').setValue('0')
    await submit(view)
    expect(view.get('give').text()).toContain('Type a whole number, 1 or more.')
    expect(field(view, 'reason').attributes('aria-invalid')).toBe('true')
    expect(api.calls('PUT', at('ai_credits'))).toHaveLength(0)
  })

  it('does not take a day of which only a part was typed for no end', async () => {
    const api = new AdminApi()
    const view = await open(path, api)
    await click(view, 'give-more')
    await field(view, 'amount').setValue('10')
    await field(view, 'reason').setValue('Why not')
    // Such a field is empty to the page, and the browser knows better.
    Object.defineProperty(field(view, 'until').element, 'validity', { value: { badInput: true }, configurable: true })
    await submit(view)
    expect(api.calls('PUT', at('ai_credits'))).toHaveLength(0)
    expect(view.get('give').text()).toContain('Type the whole date, or leave it empty.')
    expect(document.activeElement?.getAttribute('name')).toBe('until')
    Object.defineProperty(field(view, 'until').element, 'validity', { value: { badInput: false }, configurable: true })
    await field(view, 'until').setValue('2027-01-31')
    expect(view.get('give').text()).not.toContain('Type the whole date')
    await submit(view)
    expect(api.calls('PUT', at('ai_credits'))[0]?.body).toMatchObject({ until: '2027-01-31' })
  })

  it('keeps what is typed when the API refuses, and asks before it goes away', async () => {
    const api = new AdminApi().write('PUT', at('ai_credits'), fail(422, 'metric_not_limited'))
    const view = await open(path, api)
    await click(view, 'give-more')
    await field(view, 'amount').setValue('10')
    await field(view, 'reason').setValue('Why not')
    await submit(view)
    expect(view.get('give-error').text()).toContain('does not limit this')
    expect(value(view, 'reason')).toBe('Why not')
    await click(view, 'give-cancel')
    expect(dialog(view).text()).toContain('Leave without saving?')
    await confirm(view)
    expect(view.find('give').exists()).toBe(false)
  })

  it('shows what is there now when the answer got lost', async () => {
    const api = new AdminApi()
    const view = await open(path, api)
    await click(view, 'give-more')
    await field(view, 'amount').setValue('150')
    await field(view, 'reason').setValue('Tried')
    api.on('PUT', at('ai_credits'), () => {
      api.adminWorkspaces = withUsage({ ai_credits: { limit: 170, allowance: { ...given, until: null, reason: 'Tried' } } }).adminWorkspaces
      return { status: 502 }
    })
    await submit(view)
    expect(view.get('give-error').text()).toContain('may have been saved')
    expect(plain(row(view, 'ai_credits').text())).toContain('150 you gave')
    // It is saved, so closing the form asks nothing.
    await click(view, 'give-cancel')
    expect(view.find('give').exists()).toBe(false)
  })

  it('has nothing to give to a closed workspace, or on a plan without limits', async () => {
    const closed = await open(`/en/admin/workspaces/${admin.ids.home}`, new AdminApi())
    expect(closed.find('give-more').exists()).toBe(false)
    closed.wrapper.unmount()
    const none = { limit: null, plan_limit: null }
    const view = await open(path, withUsage({ ai_credits: none, storage_bytes: none, members: none }))
    expect(view.find('give-more').exists()).toBe(false)
  })
})

describe('what was given', () => {
  const start = (changes: Partial<AdminAllowance> = {}, used = 150) => withUsage({ ai_credits: { used, limit: 170, allowance: { ...given, ...changes } } })

  it('says who gave it and why, and that it is close to the limit', async () => {
    const view = await open(path, start({ given_by: admin.ref(admin.karim), until: null }))
    const text = plain(row(view, 'ai_credits').text())
    expect(text).toContain('20 from the plan and 150 كريم عادل gave, with no end date')
    expect(text).toContain('Tried the chat for us')
    expect(text).toContain('Close to the limit')
  })

  it('is in the fields to change', async () => {
    const api = start()
    const view = await open(path, api)
    await click(view, 'change-ai_credits')
    expect([value(view, 'metric'), value(view, 'amount'), value(view, 'until'), value(view, 'reason')]).toEqual(['ai_credits', '150', '2027-01-31', 'Tried the chat for us'])
    expect(view.find('replaces').exists()).toBe(true)
    await field(view, 'amount').setValue('200')
    await submit(view)
    expect(api.calls('PUT', at('ai_credits'))[0]?.body).toMatchObject({ amount: 200, until: '2027-01-31' })
  })

  it('asks before another row takes the place of what is typed, and fills the form from it', async () => {
    const storage = { limit: 2_097_152, allowance: { ...given, amount: 1_048_576, until: null, reason: 'Scans' } }
    const view = await open(path, withUsage({ ai_credits: { limit: 170, allowance: given }, storage_bytes: storage }))
    const values = () => ['metric', 'amount', 'until', 'reason'].map((name) => value(view, name))
    await click(view, 'change-ai_credits')
    await field(view, 'amount').setValue('200')
    // The same row once more is no reason to ask, or to forget.
    await click(view, 'change-ai_credits')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(value(view, 'amount')).toBe('200')
    await click(view, 'change-storage_bytes')
    expect(dialog(view).text()).toContain('Leave without saving?')
    await dialog(view).get('[data-testid="cancel"]').trigger('click')
    await settle()
    expect(values()).toEqual(['ai_credits', '200', '2027-01-31', 'Tried the chat for us'])
    await click(view, 'change-storage_bytes')
    await confirm(view)
    expect(values()).toEqual(['storage_bytes', '1', '', 'Scans'])
    expect(value(view, 'unit')).toBe('megabyte')
    expect(document.activeElement?.getAttribute('name')).toBe('amount')
    // A day that is half typed is typed too, and does not stay for the next one.
    Object.defineProperty(field(view, 'until').element, 'validity', { value: { badInput: true }, configurable: true })
    await click(view, 'change-ai_credits')
    await confirm(view)
    expect((field(view, 'until').element as HTMLInputElement).validity.badInput).toBeFalsy()
    await click(view, 'change-storage_bytes')
    // Nothing was typed in it: the next one comes at once.
    await click(view, 'change-ai_credits')
    expect(values()).toEqual(['ai_credits', '150', '2027-01-31', 'Tried the chat for us'])
  })

  it('leaves the rows alone while it is saved', async () => {
    const view = await open(path, start())
    await click(view, 'change-ai_credits')
    await field(view, 'amount').setValue('200')
    const letThrough = holdBack('PUT', at('ai_credits'))
    await submit(view)
    const buttons = () => ['change-ai_credits', 'take-ai_credits'].map((id) => view.get(id).attributes('disabled') !== undefined)
    expect(buttons()).toEqual([true, true])
    await letThrough()
    expect(buttons()).toEqual([false, false])
  })

  it('is taken back after a question that says what is left', async () => {
    const api = start()
    const view = await open(path, api)
    await click(view, 'take-ai_credits')
    const text = plain(dialog(view).text())
    expect(text).toContain('what the plan gives at once: 20')
    expect(text).toContain('used 150 already')
    expect(api.calls('DELETE', at('ai_credits'))).toHaveLength(0)
    await confirm(view)
    expect(api.calls('DELETE', at('ai_credits'))).toHaveLength(1)
    expect(row(view, 'ai_credits').find('[data-testid="given"]').exists()).toBe(false)
  })
})
