import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createScreenEvents, resetLayerState, useRouter, useWorkspaces } from '#imports'
import type { Capabilities } from '~/types/api'
import { emptyCapabilities, ids } from '../../../tests/fixtures/data'
import { FakeApi, fail, noContent } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import { AdminApi } from '../../admin/tests/support/admin-api'

isolateTests()

const modules = (...on: string[]): Capabilities['modules'] => Object.fromEntries(on.map((key) => [key, { state: 'enabled' as const }]))
function api(...on: string[]): FakeApi {
  const fake = new FakeApi().on('POST', '/events', () => ({ status: 202 }))
  for (const id of [ids.personal, ids.shop]) fake.capabilities[id] = { ...emptyCapabilities, workspace: { ...emptyCapabilities.workspace, id }, modules: modules(...on) }
  return fake
}
async function hide(): Promise<void> {
  const state = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden')
  document.dispatchEvent(new Event('visibilitychange'))
  state.mockRestore()
  await settle()
}
async function go(path: string): Promise<void> {
  await useRouter().push(path)
  await settle()
}
const sent = (fake: FakeApi) => fake.calls('POST', '/events').flatMap((request) => request.body!.events as { name: string; module: string; workspace_id: string }[])

describe('which screens were opened', () => {
  afterEach(() => resetLayerState('user'))

  it('tells the module of the layer a page is in, once, when the page is hidden', async () => {
    const fake = api('accounts', 'invoicing', 'multi_currency')
    await open('/en/app/accounts', fake)
    // Pages of other modules, of the shell, and one of a module that is off here.
    for (const path of ['/en/app/settings/invoices', '/en/app/settings/profile', '/en/app/settings/exchange-rates', '/en/app/reports', '/en/app/accounts']) await go(path)
    expect(sent(fake)).toEqual([])
    await hide()
    expect(sent(fake).map((event) => event.module)).toEqual(['accounts', 'invoicing', 'multi_currency'])
    expect(sent(fake)[0]).toEqual({ name: 'screen.opened', module: 'accounts', workspace_id: useWorkspaces().currentId.value, occurred_at: expect.any(String) })
    // Neither a header of a workspace, nor anything of the address.
    expect(fake.calls('POST', '/events')).toHaveLength(1)
    expect(fake.calls('POST', '/events')[0]!.headers).not.toHaveProperty('x-workspace-id')
    await go('/en/app/settings/invoices')
    await hide()
    expect(fake.calls('POST', '/events')).toHaveLength(1)
  })

  it('counts the home page as use of the module that is the home page', async () => {
    const fake = api('dashboard', 'accounts')
    await open('/en/app', fake)
    // The settings of the shell belong to no module.
    await go('/en/app/settings/profile')
    await hide()
    expect(sent(fake).map((event) => event.module)).toEqual(['dashboard'])
  })

  it('says nothing of the home page to an API that has no such module', async () => {
    const fake = api('accounts')
    await open('/en/app', fake)
    await hide()
    expect(sent(fake)).toEqual([])
  })

  it('counts the other workspace by itself, and not the page that closes while it opens', async () => {
    const fake = api('accounts', 'invoicing')
    await open('/en/app/invoices', fake)
    await useWorkspaces().open(ids.shop)
    await go('/en/app/accounts')
    await hide()
    expect(sent(fake).map(({ module, workspace_id }) => [module, workspace_id])).toEqual([['invoicing', ids.personal], ['accounts', ids.shop]])
  })

  it('is silent when it fails', async () => {
    const fake = api('accounts').on('POST', '/events', fail(401, 'unauthenticated'))
    const view = await open('/en/app/accounts', fake)
    await hide()
    expect(fake.calls('POST', '/events')).toHaveLength(1)
    expect(view.path()).toBe('/en/app/accounts')
    expect(view.get('toasts').text()).toBe('')
  })

  it('tells nothing of somebody who signed out', async () => {
    const fake = api('accounts')
    await open('/en/app/accounts', fake)
    resetLayerState('user')
    await hide()
    expect(sent(fake)).toEqual([])
  })

  it('tells nothing while an admin acts as the user', async () => {
    const fake = api('accounts')
    fake.headers = { 'X-Impersonation': 'active', 'X-Impersonation-Expires-At': '2099-01-01T00:00:00Z' }
    await open('/en/app/accounts', fake)
    await hide()
    expect(sent(fake)).toEqual([])
  })

  it('tells nothing from the panel', async () => {
    const panel = new AdminApi().on('POST', '/events', noContent)
    await open('/en/admin/growth', panel)
    await hide()
    expect(sent(panel)).toEqual([])
  })
})

describe('sending', () => {
  const screen = (module: string) => ({ userId: 'u1', workspaceId: 'w1', module })
  beforeEach(() => vi.useFakeTimers({ now: new Date('2026-12-31T10:00:00Z') }))

  it('waits for a quiet moment, sends at most once a minute and never more than 50', async () => {
    const send = vi.fn().mockResolvedValue(undefined)
    const events = createScreenEvents(send)
    for (let n = 0; n < 60; n++) events.opened(screen(`m${n}`))
    expect(send).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(20_000)
    expect(send).toHaveBeenCalledTimes(1)
    expect(send.mock.calls[0]![0]).toHaveLength(50)
    await vi.advanceTimersByTimeAsync(40_000)
    expect(send).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(30_000)
    expect(send).toHaveBeenCalledTimes(2)
    expect(send.mock.calls[1]![0]).toHaveLength(10)
  })

  it('tells a module again on the next day of the platform, not before, also after the page was loaded again', async () => {
    const send = vi.fn().mockRejectedValue(new Error('offline'))
    const before = createScreenEvents(send)
    before.opened(screen('invoicing'))
    before.forget()
    const again = createScreenEvents(send)
    again.opened(screen('invoicing'))
    again.flush()
    expect(send).not.toHaveBeenCalled()
    // Midnight in Cairo, 22:00 UTC.
    vi.setSystemTime(new Date('2026-12-31T22:00:01Z'))
    again.opened(screen('invoicing'))
    again.flush()
    expect(send).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(120_000)
    expect(send).toHaveBeenCalledTimes(1)
  })

  it('remembers each person by themselves', () => {
    const send = vi.fn().mockResolvedValue(undefined)
    const events = createScreenEvents(send)
    events.opened(screen('invoicing'))
    events.forget()
    events.opened({ ...screen('invoicing'), userId: 'u2' })
    events.flush()
    expect(send).toHaveBeenCalledTimes(1)
    expect(send.mock.calls[0]![0]).toHaveLength(1)
  })
})
