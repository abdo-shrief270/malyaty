import { mockNuxtImport } from '@nuxt/test-utils/runtime'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { useCapabilities, useRouter, useWorkspaceApi, useWorkspaces } from '#imports'
import { registerNav, registerQuickActions, registerWidgets } from '~/utils/registries'
import * as data from './fixtures/data'
import { FakeApi, fail, ok } from './support/fake-api'
import { addMessages, addPage, isolateTests, open, settle } from './support/nuxt'

// The /app frame and the dashboard: rendered from `GET /me/capabilities` through the registries, nothing else.

const { hardNavigate, hardReload } = vi.hoisted(() => ({ hardNavigate: vi.fn(), hardReload: vi.fn() }))
mockNuxtImport('hardNavigate', () => hardNavigate)
mockNuxtImport('hardReload', () => hardReload)

isolateTests()

/** What a feature layer does in its plugin (web/README.md). The API also sends keys this "layer" does not know. */
const run = vi.fn()
beforeEach(() => {
  run.mockReset()
  hardNavigate.mockReset()
  addPage('/app/fx-ledger')
  addMessages({
    ar: { fx: { ledger: 'الدفتر', inbox: 'الوارد', projects: 'المشاريع', company: 'الشركة', expense: 'صرفت', income: 'استلمت' }, nav: { fx_home: 'الرئيسية' } },
    en: { fx: { ledger: 'Ledger', inbox: 'Inbox', projects: 'Projects', company: 'Company', expense: 'Spent', income: 'Received' }, nav: { fx_home: 'Start' } },
  })
  registerNav({
    fx_ledger: { label: 'fx.ledger' },
    fx_inbox: { label: 'fx.inbox', group: 'fx.company', badge: () => 3 },
    fx_projects: { label: 'fx.projects' },
    fx_never_sent: { label: 'fx.ledger' },
  })
  const widget = (text: string) => defineComponent({ props: ['widgetKey', 'size'], setup: (props) => () => h('p', `${text} ${props.widgetKey} ${props.size}`) })
  registerWidgets({ fx_balance: widget('balance'), fx_upcoming: widget('upcoming'), fx_never_sent: widget('never') })
  registerQuickActions({
    'fx.expense': { label: 'fx.expense', icon: 'arrow-up-right', to: '/app/settings/profile' },
    'fx.income': { label: 'fx.income', icon: 'arrow-down-left', run },
  })
})

const inShop = () => new FakeApi({ ...data.user, last_workspace_id: data.ids.shop })
const navKeys = (view: Awaited<ReturnType<typeof open>>) => view.get('app-nav').findAll('[data-nav-key]').map((item) => item.attributes('data-nav-key'))

describe('with the empty lists the API sends today', () => {
  it('shows Home, no "More", and an empty dashboard that points at the features page', async () => {
    const view = await open('/en/app', new FakeApi())
    expect(navKeys(view)).toEqual(['home'])
    expect(view.find('nav-more-toggle').exists()).toBe(false)
    expect(view.find('widgets').exists()).toBe(false)
    expect(view.find('quick-actions').exists()).toBe(false)
    expect(view.get('empty-state').text()).toContain('Your home is empty for now')
    expect(view.get('empty-state').get('a').attributes('href')).toBe('/en/app/settings/features')
  })

  it('is in Arabic without a prefix', async () => {
    const view = await open('/app', new FakeApi())
    expect(view.get('page-title').text()).toBe('الرئيسية')
    expect(view.get('app-nav').get('[aria-current="page"]').attributes('href')).toBe('/app')
  })

  it('links the logo home', async () => {
    const view = await open('/en/app', new FakeApi())
    expect(view.get('shell-title').element.closest('a')?.getAttribute('href')).toBe('/en/app')
  })
})

describe('with the capabilities of a company', () => {
  it('renders the nav in the order of the API and leaves out keys nobody registered', async () => {
    const view = await open('/en/app', inShop())
    // `fx_home` leads to /app, so the shell does not add a Home of its own.
    expect(navKeys(view)).toEqual(['fx_home', 'fx_ledger', 'fx_inbox', 'fx_projects'])
    const nav = view.get('app-nav')
    expect(nav.get('[data-nav-key="fx_ledger"]').attributes('href')).toBe('/en/app/fx-ledger')
    expect(nav.get('[data-nav-key="fx_inbox"]').text()).toBe('Inbox3')
    expect(nav.text()).toContain('Company')
    expect(nav.text()).not.toContain('fx_')
  })

  it('keeps its own Home when the entry of the API for /app has no name here', async () => {
    const api = inShop()
    api.capabilities[data.ids.shop] = { ...data.fullCapabilities, nav: [{ key: 'fx_not_in_this_client', route: '/app', icon: 'home' }] }
    expect(navKeys(await open('/en/app', api))).toEqual(['home', 'fx_projects'])
  })

  it('keeps switched-off modules under a collapsed "More" that leads to the features page', async () => {
    const view = await open('/en/app', inShop())
    const toggle = view.get('nav-more-toggle')
    expect(toggle.attributes('aria-expanded')).toBe('false')
    expect(view.get('nav-more').isVisible()).toBe(false)
    await toggle.trigger('click')
    expect(toggle.attributes('aria-expanded')).toBe('true')
    expect(view.get('nav-more').isVisible()).toBe(true)
    expect(view.get('nav-more').get('a').attributes('href')).toBe('/en/app/settings/features#module-fx_projects')
  })

  it('renders known widgets with their size, and known quick actions', async () => {
    const view = await open('/en/app', inShop())
    expect(view.wrapper.findAll('[data-widget]').map((item) => item.text())).toEqual(['balance fx_balance sm', 'upcoming fx_upcoming lg'])
    const actions = view.get('quick-actions')
    expect(actions.findAll('[data-quick-action]').map((item) => item.text())).toEqual(['Spent', 'Received'])
    expect(actions.get('[data-quick-action="fx.expense"]').attributes('href')).toBe('/en/app/settings/profile')
    await actions.get('[data-quick-action="fx.income"]').trigger('click')
    expect(run).toHaveBeenCalledOnce()
  })
})

describe('workspaces', () => {
  it('switches workspace and rebuilds the navigation from the new capabilities', async () => {
    const api = new FakeApi()
    const view = await open('/en/app', api)
    expect(view.get('current-workspace').text()).toBe('Home')
    await view.get('workspace-switcher').trigger('click')
    await view.wrapper.get(`[data-workspace-id="${data.ids.shop}"]`).trigger('click')
    await settle()
    expect(view.get('current-workspace').text()).toBe('Al Noor Shop')
    expect(navKeys(view)).toContain('fx_ledger')
  })

  // A page of one record, which exists in one workspace only.
  const record = `/roles/${data.ids.roleAccountant}`
  const openRecord = (api: FakeApi) => open(`/en/app/settings${record}`, api)
  const recordCalls = (api: FakeApi) => api.calls('GET', record).map((call) => call.headers['x-workspace-id'])

  it('does not ask for the open record in the workspace it switches to', async () => {
    const api = new FakeApi()
    const view = await openRecord(api)
    expect(view.find('role-form').exists()).toBe(true)
    await view.wrapper.get(`[data-workspace-id="${data.ids.shop}"]`).trigger('click')
    await settle()
    expect(view.path()).toBe('/en/app')
    expect(view.get('current-workspace').text()).toBe('Al Noor Shop')
    expect(recordCalls(api)).toEqual([data.ids.personal])
  })

  it('opens a page of another workspace in place of the one that is open', async () => {
    const api = new FakeApi()
    const view = await openRecord(api)
    const asked = vi.spyOn(useRouter(), 'replace')
    await useWorkspaces().open(data.ids.shop, '/en/app/settings/members')
    await settle()
    expect(asked).toHaveBeenCalledOnce()
    expect(view.path()).toBe('/en/app/settings/members')
    expect(view.get('current-workspace').text()).toBe('Al Noor Shop')
    expect(recordCalls(api)).toEqual([data.ids.personal])
    expect(api.calls('GET', '/members').map((call) => call.headers['x-workspace-id'])).toEqual([data.ids.shop])
  })

  it('takes the record off the screen when the API refuses the workspace, twice at once', async () => {
    const api = new FakeApi()
    const view = await openRecord(api)
    api.workspaces = [data.shop]
    const calls = useWorkspaceApi()
    await Promise.allSettled([calls.get('/members'), calls.get('/roles')])
    await settle()
    expect(view.path()).toBe('/en/app')
    expect(view.find('role-form').exists()).toBe(false)
    expect(recordCalls(api)).toEqual([data.ids.personal])
  })

  it.each(['/en/app/settings/profile', '/en/app/settings/security', '/en/app/settings/devices', '/en/app/settings/data'])('opens %s for somebody without a workspace', async (path) => {
    const api = new FakeApi()
    api.workspaces = []
    const view = await open(path, api)
    expect(view.path()).toBe(path)
    expect(view.get('settings-nav').findAll('[data-settings-key]').map((item) => item.attributes('data-settings-key'))).toEqual(['profile', 'security', 'devices', 'data', 'feedback'])
    expect(view.find('sign-out').exists()).toBe(true)
    await useRouter().push('/en/app/settings/members')
    await settle()
    expect(view.path()).toBe('/en/app/welcome')
  })

  it('lets a user without a workspace create one with a form, and opens it', async () => {
    const api = new FakeApi()
    api.workspaces = []
    api.on('POST', '/workspaces', () => {
      api.workspaces = [data.personal]
      return { status: 201, body: { data: data.personal } }
    })
    const view = await open('/en/app/workspaces/new', api)
    await view.get('workspace-form').get('input[name="name"]').setValue('Home')
    await view.get('workspace-form').trigger('submit')
    await vi.waitFor(() => expect(view.path()).toBe('/en/app'))
    expect(api.calls('POST', '/workspaces')[0]?.body).toMatchObject({ type: 'personal', name: 'Home', base_currency: 'EGP' })
  })
})

describe('when something is wrong', () => {
  it('offers to try again when the capabilities do not load, and recovers', async () => {
    const api = new FakeApi().on('GET', '/me/capabilities', fail(500, 'server_error'))
    const view = await open('/en/app', api)
    expect(view.find('page-title').exists()).toBe(false)
    api.on('GET', '/me/capabilities', ok(data.emptyCapabilities))
    await view.get('error-state').get('button').trigger('click')
    await settle()
    expect(view.get('page-title').text()).toBe('Home')
  })

  it('recovers completely when the workspaces did not load at first', async () => {
    const api = inShop().on('GET', '/me/workspaces', fail(500, 'server_error'))
    const view = await open('/en/app', api)
    api.on('GET', '/me/workspaces', ok({ data: api.workspaces }))
    await view.get('error-state').get('button').trigger('click')
    await settle()
    expect(navKeys(view)).toContain('fx_ledger')
    expect(view.find('widgets').exists()).toBe(true)
  })

  it('keeps the open page and what is typed in it when a refresh fails, and says so', async () => {
    const api = new FakeApi()
    const view = await open('/en/app/settings/workspace', api)
    const name = () => view.get('workspace-settings-form').get('input[name="name"]')
    await name().setValue('Half typed')
    api.on('GET', '/me/workspaces', fail(503, 'service_unavailable'))
    await useWorkspaces().load(true)
    await settle()
    expect((name().element as HTMLInputElement).value).toBe('Half typed')
    expect(view.get('refresh-notice').text()).toContain('What you see may be out of date.')

    api.on('GET', '/me/workspaces', ok({ data: api.workspaces }))
    await view.get('refresh-retry').trigger('click')
    await settle()
    expect(view.find('refresh-notice').exists()).toBe(false)
    expect((name().element as HTMLInputElement).value).toBe('Half typed')

    api.on('GET', '/me/capabilities', fail(503, 'service_unavailable'))
    await useCapabilities().refresh({ fresh: true })
    await settle()
    expect(view.find('refresh-notice').exists()).toBe(true)
    expect((name().element as HTMLInputElement).value).toBe('Half typed')
  })

  it('reminds of an unconfirmed email and sends the link again', async () => {
    const api = new FakeApi({ ...data.user, email_verified: false })
    const view = await open('/en/app', api)
    await view.get('resend-verification').trigger('click')
    await settle()
    expect(api.calls('POST', '/auth/email/resend')).toHaveLength(1)
    expect(view.get('email-notice').text()).toContain('A new link is on its way.')
  })
})

describe('the impersonation banner', () => {
  const impersonated = () => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-22T10:30:00Z') })
    const api = new FakeApi()
    api.headers = { 'X-Impersonation': 'active', 'X-Impersonation-Expires-At': data.impersonation.expires_at }
    return api
  }

  it('is not there in an ordinary session', async () => {
    const view = await open('/en/app', new FakeApi())
    expect(view.find('impersonation-banner').exists()).toBe(false)
  })

  it('says who is viewed, by whom and for how long, and ends it', async () => {
    const api = impersonated().on('DELETE', '/impersonation', { status: 204 })
    const view = await open('/en/app', api)
    const banner = view.get('impersonation-banner')
    expect(banner.text()).toContain('Abdo Hassan')
    expect(banner.text()).toContain('Nour Support')
    expect(view.get('impersonation-time').text()).toMatch(/^\d+:\d\d$/)
    await view.get('impersonation-end').trigger('click')
    await settle()
    expect(hardNavigate).toHaveBeenCalledWith('/en/admin')
  })

  it('leaves the profile of the user alone when support changes the language', async () => {
    const api = impersonated()
    const view = await open('/en/app', api)
    await view.get('switch-locale').trigger('click')
    await settle()
    expect(api.calls('PATCH', '/me')).toHaveLength(0)
  })

  it('keeps running, without a time, when only this clock is past the end', async () => {
    const api = impersonated().on('DELETE', '/impersonation', { status: 204 })
    vi.setSystemTime(new Date('2026-12-22T18:00:00Z'))
    const view = await open('/en/app', api)
    await new Promise((resolve) => setTimeout(resolve, 1100))
    await settle()
    expect(view.get('impersonation-banner').text()).toContain('Abdo Hassan')
    expect(view.find('impersonation-time').exists()).toBe(false)
    await view.get('impersonation-end').trigger('click')
    await settle()
    expect(api.calls('DELETE', '/impersonation')).toHaveLength(1)
  })

  it('says so when the time ran out', async () => {
    const api = impersonated()
    const view = await open('/en/app', api)
    api.headers = {}
    api.on('GET', '/me/devices', fail(401, 'impersonation_expired'))
    await useRouter().push('/en/app/settings/devices')
    await settle()
    expect(view.get('impersonation-banner').text()).toContain('ran out of time')
    await view.get('impersonation-leave').trigger('click')
    await settle()
    expect(hardNavigate).toHaveBeenCalledWith('/en/admin')
  })
})
