import { describe, expect, it, vi } from 'vitest'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import * as admin from './fixtures/admin'
import { AdminApi } from './support/admin-api'
import { click, confirm, dialog, plain } from './support/view'

isolateTests()

const path = `/en/admin/workspaces/${admin.ids.shop}`
const at = `/admin/workspaces/${admin.ids.shop}`
const withModules = { ...admin.shop, modules: admin.workspaceModules }
const start = () => {
  const api = new AdminApi()
  api.adminWorkspaces = [withModules, admin.home]
  return api
}

describe('workspaces', () => {
  it('lists them, limited to a plan by the address', async () => {
    const api = new AdminApi()
    const view = await open(`/en/admin/workspaces?plan_id=${admin.ids.free}&type=business&closed=false`, api)
    expect(Object.fromEntries(api.calls('GET', '/admin/workspaces')[0]!.query)).toMatchObject({ 'filter[plan_id]': admin.ids.free, 'filter[type]': 'business', 'filter[closed]': 'false' })
    expect(view.get('workspaces').text()).toContain('متجر النور')
  })

  it('lists the ones close to a limit, from the address or the filter', async () => {
    const api = new AdminApi()
    const view = await open('/en/admin/workspaces?near_limit=true', api)
    expect(api.calls('GET', '/admin/workspaces')[0]!.query.get('filter[near_limit]')).toBe('true')
    expect(view.get('workspaces').text()).toContain('متجر النور')
    expect(plain(view.get('near-limits').text())).toBe('Close to its limit: Messages to Claude')
    await view.wrapper.get('select[name="near_limit"]').setValue('')
    await settle()
    expect(view.find('near-limits').exists()).toBe(false)
    expect(api.calls('GET', '/admin/workspaces').at(-1)!.query.has('filter[near_limit]')).toBe(false)
  })

  it('shows members, invitations and usage, telling 0 from no limit', async () => {
    const view = await open(path, start())
    expect(view.get('workspace-members').text()).toContain('mona@example.com')
    const usage = (metric: string) => view.get('usage').get(`[data-metric="${metric}"]`)
    expect(usage('ai_credits').text()).toContain('Limit reached')
    expect(usage('storage_bytes').text()).toContain('50 MBof150 MB')
    expect(usage('webhook_events').text()).toContain('none in this plan')
    expect(usage('api_requests').text()).toContain('no limit')
  })

  it('shows storage that nobody uses as nothing, in a unit that people know', async () => {
    const api = new AdminApi()
    api.adminWorkspaces = [{ ...withModules, usage: withModules.usage.map((row) => (row.metric === 'storage_bytes' ? { ...row, used: 0 } : row)) }]
    const view = await open(path, api)
    expect(view.get('usage').get('[data-metric="storage_bytes"]').text()).toContain('0 MBof150 MB')
  })

  it('leaves out of "Needs" what is there for everybody', async () => {
    const api = new AdminApi()
    api.adminWorkspaces = [{ ...admin.shop, modules: admin.workspaceModules.map((module) => ({ ...module, requires: ['tenancy', 'ai', ...module.requires] })) }]
    const view = await open(path, api)
    expect(view.get('modules').get('[data-module="goals"]').text()).toContain('Needs: Budgets')
    expect(view.get('modules').get('[data-module="planning"]').text()).not.toContain('Needs')
  })

  it('changes the plan after a confirmation that names both', async () => {
    const api = start().write('PUT', '/admin/workspaces/*/plan', () => ok({ data: { ...withModules, plan: { id: admin.ids.pro, key: 'pro_yearly', name: 'Pro' } }, meta: { changed: true } }))
    const view = await open(path, api)
    await click(view, 'change-plan-open')
    await view.wrapper.get('select[name="plan"]').setValue(admin.ids.pro)
    await view.get('change-plan').get('form').trigger('submit')
    await settle()
    expect(plain(dialog(view).text())).toContain('Put متجر النور on the plan Pro?')
    await confirm(view)
    expect(api.calls('PUT', `${at}/plan`)[0]?.body).toEqual({ plan_id: admin.ids.pro })
    expect(plain(view.wrapper.text())).toContain('Pro plan')
  })

  it('says when the owner closed it, and until when it can come back', async () => {
    const closed = { ...withModules, closed: true, closed_at: '2026-12-22T11:00:00Z', purge_after: '2027-01-21T11:00:00Z' }
    const view = await open(path, start().read('/admin/workspaces/*', () => ok({ data: closed })))
    const notice = plain(view.get('closed-notice').text())
    expect(notice).toContain('Closed by its owner')
    expect(notice).toContain('2027')
  })

  it('closes with a reason and opens again', async () => {
    const api = start()
      .write('POST', '/admin/workspaces/*/close', () => ok({ data: { ...withModules, closed: true, closed_at: '2026-12-22T11:00:00Z' } }))
      .write('POST', '/admin/workspaces/*/restore', () => ok({ data: withModules }))
    const view = await open(path, api)
    await click(view, 'close')
    await dialog(view).get('textarea').setValue('Asked by the owner')
    await confirm(view)
    expect(api.calls('POST', `${at}/close`)[0]?.body).toEqual({ reason: 'Asked by the owner' })
    expect(view.find('closed-notice').exists()).toBe(true)
    await click(view, 'restore')
    await confirm(view)
    expect(view.find('closed-notice').exists()).toBe(false)
  })
})

describe('when a workspace was used', () => {
  it('says it for the workspace and for each feature', async () => {
    vi.useFakeTimers({ now: new Date('2026-12-31T10:00:00Z'), toFake: ['Date'] })
    const api = new AdminApi()
    api.adminWorkspaces = [{ ...admin.shop, modules: admin.workspaceModules }]
    const view = await open(path, api)
    expect(view.get('last-used-on').text()).toBe('today')
    const used = (key: string) => view.get('modules').get(`[data-module="${key}"] [data-testid="last-used"]`).text()
    expect(used('transactions')).toBe('Last used: today')
    expect(used('budgets')).toBe('Last used: 4 Dec')
    expect(used('goals')).toBe('Never used')
  })

  it('does not call a feature unused when it could not be asked', async () => {
    const api = new AdminApi().read('/admin/workspaces/*/activity', () => fail(500, 'server_error'))
    api.adminWorkspaces = [{ ...admin.shop, modules: admin.workspaceModules }]
    const view = await open(path, api)
    expect(view.find('last-used').exists()).toBe(false)
    expect(view.get('activity-error').text()).toContain('Try again')
  })
})

describe('the module switches', () => {
  it('cannot switch a core module, nor one that is ruled out', async () => {
    const view = await open(path, start())
    expect(view.find('switch-transactions').exists()).toBe(false)
    expect(view.get('switch-zakat').get('button').attributes('disabled')).toBeDefined()
    const assistant = view.get('modules').get('[data-module="assistant"]').text()
    expect(assistant).toContain("Not in the workspace's plan")
    expect(assistant).toContain('comes back when a plan includes it')
  })

  it('names everything that comes on with a module, not only what it asks for itself', async () => {
    const off = (key: string, requires: string[]) => ({ ...withModules.modules[0]!, key, requires, required_by: [], core: false, state: 'available' as const, reason: null, switched_on: false })
    const view = await open(at.replace('/admin', '/en/admin'), start().on('GET', at, ok({ data: { ...withModules, modules: [off('goals', ['budgets']), off('budgets', ['reports']), off('reports', [])] } })))
    expect(plain(view.get('modules').get('[data-module="goals"]').text())).toMatch(/Also turns on: .+ and .+/)
  })

  it('keeps a module on that others need, and names them', async () => {
    const api = start().write('PATCH', '/admin/workspaces/*/modules/*', fail(409, 'module_required', { module: 'budgets', dependants: ['goals'] }))
    const view = await open(path, api)
    await view.get('switch-budgets').get('button').trigger('click')
    expect(plain(dialog(view).text())).toContain('Turn Budgets off for متجر النور?')
    await confirm(view)
    expect(api.calls('PATCH', `${at}/modules/budgets`)[0]?.body).toEqual({ enabled: false })
    expect(dialog(view).text()).toContain('Still needed by: Goals. Switch those off first.')
    expect(view.get('switch-budgets').get('button').attributes('aria-checked')).toBe('true')
  })

  it.each([
    ['plan', "The workspace's plan does not include this feature"],
    ['workspace_type', 'is not made for this type of workspace'],
  ])('explains module_unavailable: %s', async (reason, text) => {
    const api = start().write('PATCH', '/admin/workspaces/*/modules/*', fail(422, 'module_unavailable', { module: 'planning', reason }))
    const view = await open(path, api)
    await view.get('switch-forecast').get('button').trigger('click')
    await settle()
    expect(view.get('module-error').text()).toContain(text)
    expect(view.get('switch-forecast').get('button').attributes('aria-checked')).toBe('false')
  })

  it('says what came on together', async () => {
    const on = withModules.modules.map((module) => (['forecast', 'planning'].includes(module.key) ? { ...module, state: 'enabled' as const, switched_on: true } : module))
    const api = start().write('PATCH', '/admin/workspaces/*/modules/*', () => ok({ data: { ...withModules, modules: on }, meta: { changed: ['planning', 'forecast'] } }))
    const view = await open(path, api)
    expect(view.get('modules').get('[data-module="forecast"]').text()).toContain('Also turns on: Debt plan')
    await view.get('switch-forecast').get('button').trigger('click')
    await settle()
    expect(view.get('toasts').text()).toContain('Forecast is on. Also turned on: Debt plan.')
    expect(view.get('switch-forecast').get('button').attributes('aria-checked')).toBe('true')
  })
})
