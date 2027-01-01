import { mockNuxtImport } from '@nuxt/test-utils/runtime'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { isApiError, useApi, useCapabilities, useIdentity, useImpersonation, useRouter, useSession, useState, useToasts, useWorkspaceApi, useWorkspaces } from '#imports'
import { registerSignOutStep, registerStateReset } from '~/utils/registries'
import * as data from './fixtures/data'
import { FakeApi, challenged, fail, ok, signedIn } from './support/fake-api'
import { isolateTests, settle, useFakeApi } from './support/nuxt'

// The composables that hold who is signed in, where they work and what they may do.

const { hardNavigate, hardReload } = vi.hoisted(() => ({ hardNavigate: vi.fn(), hardReload: vi.fn() }))
mockNuxtImport('hardNavigate', () => hardNavigate)
mockNuxtImport('hardReload', () => hardReload)

isolateTests()
beforeEach(() => {
  hardNavigate.mockReset()
  hardReload.mockReset()
})

const other = { ...data.user, id: data.ids.sara, name: 'Sara Nabil', email: 'sara@example.com' }

async function start(api = new FakeApi()) {
  useFakeApi(api)
  await useSession().load()
  await useWorkspaces().load()
  await useCapabilities().refresh()
  return api
}

describe('useSession', () => {
  it('asks once who is signed in, however many ask', async () => {
    const api = useFakeApi(new FakeApi())
    const session = useSession()
    await Promise.all([session.load(), session.load()])
    await session.load()
    expect(session.user.value?.id).toBe(data.ids.user)
    expect(session.status.value).toBe('user')
    expect(api.calls('GET', '/me')).toHaveLength(1)
  })

  it('is a guest after 401, without the "you were signed out" message', async () => {
    useFakeApi(new FakeApi(null))
    const session = useSession()
    await expect(session.load()).resolves.toBeNull()
    expect(session.status.value).toBe('guest')
    expect(useToasts().toasts.value).toEqual([])
  })

  it('does not take a failing API for "signed out"', async () => {
    useFakeApi(new FakeApi().on('GET', '/me', fail(500, 'server_error')))
    const session = useSession()
    await expect(session.load()).rejects.toMatchObject({ status: 500 })
    expect(session.status.value).toBe('unknown')
  })

  it('signs in with a second factor in two steps', async () => {
    const api = useFakeApi(new FakeApi(null))
    api.on('POST', '/auth/login', ok({ data: challenged('ch-1') })).on('POST', '/auth/2fa/challenge', ok({ data: signedIn(data.user) }))
    const session = useSession()
    await expect(session.login({ email: 'a@example.com', password: 'x' })).resolves.toMatchObject({ two_factor_required: true, challenge: 'ch-1' })
    expect(session.user.value).toBeNull()
    await session.answerChallenge('ch-1', { code: '123456' })
    expect(session.user.value?.id).toBe(data.ids.user)
    expect(api.calls('POST', '/auth/2fa/challenge')[0]?.body).toEqual({ code: '123456', challenge: 'ch-1' })
  })

  it('leaves nothing of an earlier user behind when somebody signs in', async () => {
    await start()
    expect(useCapabilities().capabilities.value).not.toBeNull()
    await useSession().login({ email: 'other@example.com', password: 'x' })
    expect(useCapabilities().capabilities.value).toBeNull()
    expect(useWorkspaces().list.value).toEqual([])
  })

  it('lets the layers end what they have on the device first, and takes it back when signing out fails', async () => {
    const api = await start()
    const failed = vi.fn()
    const sessions: boolean[] = []
    registerSignOutStep({ before: async () => sessions.push(api.user !== null), failed })
    registerSignOutStep({ before: () => Promise.reject(new Error('no')) })
    api.on('POST', '/auth/logout', fail(500, 'server_error'))
    await expect(useSession().logout()).rejects.toSatisfy(isApiError)
    expect(failed).toHaveBeenCalledOnce()
    api.on('POST', '/auth/logout', () => {
      api.user = null
      return { status: 204 }
    })
    await useSession().logout()
    expect(sessions).toEqual([true, true])
    expect(failed).toHaveBeenCalledOnce()
    expect(hardNavigate).toHaveBeenCalledOnce()
  })

  it('signs out with a full page load, also when the session was gone already', async () => {
    const api = await start()
    api.on('POST', '/auth/logout', fail(401, 'unauthenticated'))
    await useSession().logout()
    expect(hardNavigate).toHaveBeenCalledWith('/auth/sign-in')
    expect(useSession().user.value).toBeNull()
  })

  it('stays signed in when signing out fails', async () => {
    const api = await start()
    api.on('POST', '/auth/logout', fail(500, 'server_error'))
    await expect(useSession().logout()).rejects.toSatisfy(isApiError)
    expect(hardNavigate).not.toHaveBeenCalled()
    expect(useSession().user.value).not.toBeNull()
  })

  it('leaves for sign-in with a full page load and the way back when the session ends, once for several calls', async () => {
    const api = await start()
    await useRouter().replace('/app/settings/members')
    await settle()
    api.user = null
    const calls = useWorkspaceApi()
    await Promise.allSettled([calls.get('/members'), calls.get('/roles')])
    expect(hardNavigate.mock.calls).toEqual([['/auth/sign-in?redirect=/app/settings/members&session=ended']])
  })

  it('empties what a layer keeps when the user or the workspace changes', async () => {
    const draft = useState<string | null>('fx:draft', () => null)
    const changes: string[] = []
    registerStateReset((change) => {
      changes.push(change)
      draft.value = null
    })
    const api = await start()
    draft.value = 'of Home'
    await useWorkspaces().switchTo(data.ids.shop)
    expect(draft.value).toBeNull()
    draft.value = 'of Abdo'
    api.user = null
    await useWorkspaceApi().get('/members').catch(() => undefined)
    expect(draft.value).toBeNull()
    draft.value = 'left over'
    await useSession().login({ email: 'other@example.com', password: 'x' })
    expect(draft.value).toBeNull()
    expect(changes).toEqual(['workspace', 'user', 'user'])
  })

  it('registers without the timezone when that alone is refused, and only then', async () => {
    const api = useFakeApi(new FakeApi(null))
    const refuse = (...fields: string[]) =>
      api.on('POST', '/auth/register', ({ body }) =>
        body?.timezone ? fail(422, 'validation_failed', { fields: Object.fromEntries(fields.map((field) => [field, ['No.']])) }) : { status: 201, body: { data: signedIn(data.user) } },
      )
    const input = { name: 'Mona', email: 'mona@example.com', password: 'secret-password', timezone: 'Mars/Olympus' }
    refuse('timezone', 'email')
    await expect(useSession().register(input)).rejects.toMatchObject({ code: 'validation_failed' })
    expect(api.calls('POST', '/auth/register')).toHaveLength(1)
    refuse('timezone')
    await expect(useSession().register(input)).resolves.toMatchObject({ user: { id: data.ids.user } })
    expect(api.calls('POST', '/auth/register').map((call) => call.body?.timezone)).toEqual(['Mars/Olympus', 'Mars/Olympus', undefined])
  })
})

describe('useWorkspaces', () => {
  it('opens the first workspace when nothing else is known', async () => {
    await start()
    expect(useWorkspaces().current.value?.id).toBe(data.ids.personal)
  })

  it('prefers what this browser remembers, then the last one the API knows', async () => {
    const api = new FakeApi({ ...data.user, last_workspace_id: data.ids.shop })
    await start(api)
    expect(useWorkspaces().currentId.value).toBe(data.ids.shop)

    useWorkspaces().reset()
    window.localStorage.setItem(`current-workspace:${data.ids.user}`, data.ids.personal)
    await useWorkspaces().load()
    expect(useWorkspaces().currentId.value).toBe(data.ids.personal)
  })

  it('ignores a remembered workspace the user is no longer in', async () => {
    window.localStorage.setItem(`current-workspace:${data.ids.user}`, '01jtest0000000000000000gone')
    await start()
    expect(useWorkspaces().currentId.value).toBe(data.ids.personal)
  })

  it('refetches capabilities on switch, sends the new header and remembers the choice', async () => {
    const api = await start()
    await useWorkspaces().switchTo(data.ids.shop)
    expect(useCapabilities().capabilities.value?.workspace.id).toBe(data.ids.shop)
    expect(api.calls('GET', '/me/capabilities').at(-1)?.headers['x-workspace-id']).toBe(data.ids.shop)
    expect(window.localStorage.getItem(`current-workspace:${data.ids.user}`)).toBe(data.ids.shop)
  })

  it('does not switch to a workspace that is not in the list', async () => {
    const api = await start()
    await useWorkspaces().switchTo('01jtest0000000000000000gone')
    expect(useWorkspaces().currentId.value).toBe(data.ids.personal)
    expect(api.calls('GET', '/me/capabilities')).toHaveLength(1)
  })

  it('keeps a failure for the layout to show', async () => {
    const api = new FakeApi().on('GET', '/me/workspaces', fail(500, 'server_error'))
    await start(api)
    expect(useWorkspaces().error.value).toMatchObject({ status: 500 })
    expect(useWorkspaces().loaded.value).toBe(false)
  })

  it('opens another workspace when the API refuses the current one', async () => {
    const api = await start()
    api.workspaces = [data.shop]
    await useWorkspaceApi().get('/members').catch(() => undefined)
    await settle()
    expect(useWorkspaces().currentId.value).toBe(data.ids.shop)
    expect(useCapabilities().capabilities.value?.workspace.id).toBe(data.ids.shop)
  })
})

describe('useIdentity: another tab changed who is signed in', () => {
  it('loads the page again when the tab comes back to the front', async () => {
    const api = await start()
    window.dispatchEvent(new Event('focus'))
    await settle()
    expect(hardReload).not.toHaveBeenCalled()
    api.user = other
    window.dispatchEvent(new Event('focus'))
    document.dispatchEvent(new Event('visibilitychange'))
    await settle()
    expect(hardReload).toHaveBeenCalledOnce()
    expect(api.calls('GET', '/me')).toHaveLength(3)
  })

  it('does not ask for a guest, and stays when the API does not answer', async () => {
    const api = useFakeApi(new FakeApi(null))
    await useSession().load()
    window.dispatchEvent(new Event('focus'))
    await settle()
    expect(api.calls('GET', '/me')).toHaveLength(1)

    api.user = data.user
    await useSession().load(true)
    api.on('GET', '/me', fail(500, 'server_error'))
    window.dispatchEvent(new Event('focus'))
    await settle()
    expect(hardReload).not.toHaveBeenCalled()
  })

  it('sends no write on the account as somebody else', async () => {
    const api = await start()
    api.user = other
    await expect(useApi().patch('/me', { name: 'Abdo' })).rejects.toMatchObject({ code: 'identity_changed' })
    expect(api.calls('PATCH', '/me')).toHaveLength(0)
    expect(hardReload).toHaveBeenCalled()
  })

  it('lets a tenant write wait for the check once the tab was in the background, and only then', async () => {
    const api = await start()
    api.on('POST', '/transactions', { status: 201, body: { data: {} } })
    await useIdentity().confirm()
    const asked = api.calls('GET', '/me').length
    await useWorkspaceApi().post('/transactions', {})
    expect(api.calls('GET', '/me')).toHaveLength(asked)

    window.dispatchEvent(new Event('blur'))
    api.user = other
    await expect(useWorkspaceApi().post('/transactions', {})).rejects.toMatchObject({ code: 'identity_changed' })
    expect(api.calls('POST', '/transactions')).toHaveLength(1)
  })

  it('asks after 403 workspace_forbidden before it opens a workspace of somebody else', async () => {
    const api = await start()
    api.user = other
    api.workspaces = [data.shop]
    await useWorkspaceApi().get('/members').catch(() => undefined)
    await settle()
    expect(hardReload).toHaveBeenCalledOnce()
    expect(useWorkspaces().currentId.value).toBe(data.ids.personal)
  })

  it('notices an impersonation that starts or ends in another tab, by the headers', async () => {
    const api = await start()
    api.user = other
    api.headers = { 'X-Impersonation': 'active', 'X-Impersonation-Expires-At': '2099-01-01T00:00:00Z' }
    await useCapabilities().refresh()
    await settle()
    expect(hardReload).toHaveBeenCalled()

    // The page loaded again: this tab shows the user support acts as.
    useSession().establish(other)
    await settle()
    hardReload.mockReset()
    api.user = data.user
    api.headers = {}
    await useCapabilities().refresh()
    await settle()
    expect(hardReload).toHaveBeenCalled()
  })
})

describe('useCapabilities', () => {
  it('answers permission and field questions from the API, and "no" before it answered', async () => {
    const { can, field } = useCapabilities()
    expect(can('tenancy.manage')).toBe(false)
    await start()
    expect(can('tenancy.manage')).toBe(true)
    expect(can('accounts.view')).toBe(false)
    await useWorkspaces().switchTo(data.ids.shop)
    expect(field('transaction.cost_center')).toBe(true)
    expect(field('transaction.project')).toBe(false)
    expect(field('never.heard_of')).toBe(false)
  })

  it('answers "no" for a module that is switched off, whatever the role holds, and "yes" for one the member only hid', async () => {
    await start()
    await useWorkspaces().switchTo(data.ids.shop)
    const { can, capabilities } = useCapabilities()
    const keys = ['fx_ledger.view', 'fx_quiet.view', 'fx_projects.view', 'fx_locked.view', 'tenancy.manage']
    capabilities.value = { ...capabilities.value!, permissions: keys }
    expect(keys.filter(can)).toEqual(['fx_ledger.view', 'fx_quiet.view', 'tenancy.manage'])
  })

  it('refetches when a call answers 403 module_disabled', async () => {
    const api = await start()
    api.on('GET', '/fx', fail(403, 'module_disabled'))
    await useWorkspaceApi().get('/fx').catch(() => undefined)
    await settle()
    expect(api.calls('GET', '/me/capabilities')).toHaveLength(2)
  })

  it('is loading, not idle, when two refusals at once open another workspace', async () => {
    const api = await start()
    api.workspaces = [data.shop]
    const answer = globalThis.fetch
    let release: () => void = () => undefined
    const held = new Promise<void>((resolve) => (release = resolve))
    vi.stubGlobal('fetch', async (url: string, init: RequestInit) => {
      if (url.includes('/me/capabilities')) await held
      return answer(url, init)
    })
    const calls = useWorkspaceApi()
    await Promise.allSettled([calls.get('/members'), calls.get('/roles')])
    await settle()
    expect(useWorkspaces().currentId.value).toBe(data.ids.shop)
    expect(useCapabilities().capabilities.value).toBeNull()
    expect(useCapabilities().status.value).toBe('loading')
    expect(api.calls('GET', '/me/workspaces')).toHaveLength(2)
    release()
    await settle()
    expect(useCapabilities().status.value).toBe('ready')
  })

  it('keeps what is on screen when a refetch fails, and reports a failed first load', async () => {
    const api = await start()
    api.on('GET', '/me/capabilities', fail(500, 'server_error'))
    await useCapabilities().refresh()
    expect(useCapabilities().status.value).toBe('ready')
    expect(useCapabilities().capabilities.value).not.toBeNull()

    useCapabilities().reset()
    await useCapabilities().refresh()
    expect(useCapabilities().status.value).toBe('error')
  })

  it('lets the newest answer win when an older one arrives late', async () => {
    await start()
    const answers: ((response: Response) => void)[] = []
    vi.stubGlobal('fetch', () => new Promise<Response>((resolve) => answers.push(resolve)))
    const { refresh, capabilities } = useCapabilities()
    const older = refresh()
    const newer = refresh({ fresh: true })
    const answer = (role: string) => new Response(JSON.stringify({ ...data.emptyCapabilities, role }))
    answers[1]?.(answer('new'))
    await newer
    answers[0]?.(answer('old'))
    await older
    expect(capabilities.value?.role).toBe('new')
  })
})

describe('useImpersonation', () => {
  const headers = { 'X-Impersonation': 'active', 'X-Impersonation-Expires-At': data.impersonation.expires_at }

  async function impersonated() {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-22T10:30:00Z') })
    const api = new FakeApi()
    api.headers = headers
    await start(api)
    await settle()
    return api
  }

  it('starts from the header of any answer and fetches the names once', async () => {
    const api = await impersonated()
    const { state, now, secondsLeft } = useImpersonation()
    expect(state.value).toMatchObject({ active: true, expired: false, info: { admin: { name: 'Nour Support' } } })
    now.value = Date.now()
    expect(secondsLeft.value).toBe(30 * 60)
    expect(api.calls('GET', '/impersonation')).toHaveLength(1)
  })

  it('is over when a good answer comes without the header', async () => {
    const api = await impersonated()
    api.headers = {}
    await useCapabilities().refresh()
    expect(useImpersonation().state.value.active).toBe(false)
  })

  it('ends through the API and goes to the admin panel', async () => {
    const api = await impersonated()
    api.on('DELETE', '/impersonation', { status: 204 })
    await useImpersonation().end()
    expect(api.calls('DELETE', '/impersonation')).toHaveLength(1)
    expect(hardNavigate).toHaveBeenCalledWith('/admin')
  })

  it('counts an impersonation that ended elsewhere as ended, and stays put on another failure', async () => {
    const api = await impersonated()
    api.on('DELETE', '/impersonation', fail(500, 'server_error'))
    await expect(useImpersonation().end()).rejects.toMatchObject({ status: 500 })
    expect(hardNavigate).not.toHaveBeenCalled()
    api.on('DELETE', '/impersonation', fail(404, 'not_impersonating'))
    await useImpersonation().end()
    expect(hardNavigate).toHaveBeenCalledWith('/admin')
  })

  it('believes the API and not the clock about the end', async () => {
    const api = await impersonated()
    const { state, askWhetherOver } = useImpersonation()
    vi.setSystemTime(new Date('2026-12-22T13:00:00Z'))
    askWhetherOver()
    await settle()
    expect(state.value).toMatchObject({ active: true, expired: false })
    expect(api.calls('GET', '/impersonation')).toHaveLength(2)
    // Not every second.
    askWhetherOver()
    expect(api.calls('GET', '/impersonation')).toHaveLength(2)

    vi.setSystemTime(new Date('2026-12-22T13:01:00Z'))
    api.on('GET', '/impersonation', fail(401, 'impersonation_expired'))
    askWhetherOver()
    await settle()
    expect(state.value).toMatchObject({ active: false, expired: true })
  })

  it('counts by the clock of the API when it can be read', async () => {
    const api = await impersonated()
    api.headers = { ...headers, Date: 'Tue, 22 Dec 2026 10:50:00 GMT' }
    await useCapabilities().refresh()
    const { now, secondsLeft } = useImpersonation()
    now.value = Date.now()
    expect(secondsLeft.value).toBe(10 * 60)
  })

  it('ends it before going back to the panel, also after the time ran out', async () => {
    const api = await impersonated()
    useImpersonation().markExpired()
    api.on('DELETE', '/impersonation', fail(500, 'server_error'))
    await expect(useImpersonation().leave()).rejects.toMatchObject({ status: 500 })
    expect(hardNavigate).not.toHaveBeenCalled()
    api.on('DELETE', '/impersonation', fail(401, 'impersonation_expired'))
    await useImpersonation().leave()
    expect(api.calls('DELETE', '/impersonation')).toHaveLength(2)
    expect(hardNavigate).toHaveBeenCalledWith('/admin')
  })

  it('says when an action is refused', async () => {
    const api = await impersonated()
    api.on('PATCH', '/x', fail(403, 'impersonation_forbidden'))
    await useWorkspaceApi().patch('/x').catch(() => undefined)
    expect(useToasts().toasts.value).toHaveLength(1)
  })

  it('stays on the page when the time ran out, and is forgotten when somebody signs in', async () => {
    const api = await impersonated()
    await useRouter().replace('/app/settings/profile')
    api.headers = {}
    api.on('GET', '/roles', fail(401, 'impersonation_expired')).on('GET', '/members', fail(401, 'unauthenticated'))
    await useWorkspaceApi().get('/roles').catch(() => undefined)
    await useWorkspaceApi().get('/members').catch(() => undefined)
    await settle()
    expect(useImpersonation().state.value).toMatchObject({ active: false, expired: true })
    expect(useRouter().currentRoute.value.path).toBe('/app/settings/profile')

    await useSession().login({ email: 'a@example.com', password: 'x' })
    expect(useImpersonation().state.value.expired).toBe(false)
  })
})
