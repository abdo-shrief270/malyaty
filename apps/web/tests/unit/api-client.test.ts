import { describe, expect, it, vi } from 'vitest'
import type { ApiClientConfig, ApiClientEvents, ApiError } from '../../app/utils/api-client'
import { buildQuery, createApiClients, isApiError } from '../../app/utils/api-client'

type Answer = { status?: number; body?: unknown; text?: string; headers?: Record<string, string> }

function setup(answers: Answer[] = [], options: { cookie?: string | null; workspaceId?: string | null | (() => string | null); beforeWrite?: ApiClientConfig['beforeWrite']; events?: ApiClientEvents; cookieAfterCsrf?: string } = {}) {
  let cookie = options.cookie === undefined ? 'token-1' : options.cookie
  const calls: { url: string; init: RequestInit & { headers: Record<string, string> } }[] = []
  const fetchMock = vi.fn(async (url: string, init: RequestInit) => {
    calls.push({ url, init: init as (typeof calls)[number]['init'] })
    if (url.endsWith('/sanctum/csrf-cookie')) {
      cookie = options.cookieAfterCsrf ?? 'fresh'
      return new Response(null, { status: 204 })
    }
    const { status = 200, body, text, headers } = answers.shift() ?? {}
    return new Response(status === 204 ? null : (text ?? JSON.stringify(body ?? { data: null })), { status, headers })
  })
  const clients = createApiClients({
    baseURL: 'https://api.test/',
    locale: () => 'ar',
    workspaceId: () => (typeof options.workspaceId === 'function' ? options.workspaceId() : options.workspaceId === undefined ? 'ws-1' : options.workspaceId),
    beforeWrite: options.beforeWrite,
    events: options.events,
    fetch: fetchMock as unknown as typeof fetch,
    cookie: (name) => (name === 'XSRF-TOKEN' ? cookie : null),
  })
  return { ...clients, calls }
}

const caught = async (promise: Promise<unknown>): Promise<ApiError> => {
  const error = await promise.then(
    () => null,
    (cause: unknown) => cause,
  )
  if (!isApiError(error)) throw new Error(`expected an ApiError, got ${String(error)}`)
  return error
}

const failure = (status: number, code: string, details: Record<string, unknown> = {}): Answer => ({ status, body: { error: { code, message: 'Sentence from the API.', details } } })

describe('requests', () => {
  it('goes to /api/v1 with the session cookie and the language of the page', async () => {
    const { user, calls } = setup([{ body: { data: 1 } }])
    await expect(user.get('/me')).resolves.toEqual({ data: 1 })
    expect(calls[0]?.url).toBe('https://api.test/api/v1/me')
    expect(calls[0]?.init).toMatchObject({ method: 'GET', credentials: 'include', headers: { Accept: 'application/json', 'Accept-Language': 'ar' } })
  })

  it('sends X-Workspace-Id on tenant calls and nowhere else', async () => {
    const { user, workspace, calls } = setup()
    await user.get('/me')
    await workspace.get('/members')
    expect(calls[0]?.init.headers).not.toHaveProperty('X-Workspace-Id')
    expect(calls[1]?.init.headers['X-Workspace-Id']).toBe('ws-1')
  })

  it('refuses a tenant call without a workspace before it reaches the API', async () => {
    const { workspace, calls } = setup([], { workspaceId: null })
    expect((await caught(workspace.get('/members'))).code).toBe('workspace_missing')
    expect(calls).toHaveLength(0)
  })

  it('writes cursor, filter and list parameters the way the API reads them', () => {
    expect(decodeURIComponent(buildQuery({ cursor: 'abc', limit: 25, filter: { status: 'active', occurred_on: { from: '2026-12-01' } }, ids: ['a', 'b'] }))).toBe(
      'cursor=abc&limit=25&filter[status]=active&filter[occurred_on][from]=2026-12-01&ids[]=a&ids[]=b',
    )
    expect(buildQuery({ cursor: null, q: '', page: undefined })).toBe('')
  })

  it('answers undefined for 204', async () => {
    const { user } = setup([{ status: 204 }])
    await expect(user.delete('/me/devices/1')).resolves.toBeUndefined()
  })
})

describe('CSRF', () => {
  it('sends the cookie back as X-XSRF-TOKEN on writes only', async () => {
    const { user, calls } = setup()
    await user.get('/me')
    await user.patch('/me', { name: 'A' })
    expect(calls[0]?.init.headers).not.toHaveProperty('X-XSRF-TOKEN')
    expect(calls[1]?.init.headers['X-XSRF-TOKEN']).toBe('token-1')
    expect(calls[1]?.init.body).toBe('{"name":"A"}')
  })

  it('fetches the cookie once before the first writes', async () => {
    const { user, calls } = setup([], { cookie: null })
    await Promise.all([user.post('/auth/login', {}), user.post('/auth/login', {})])
    expect(calls.filter((call) => call.url === 'https://api.test/sanctum/csrf-cookie')).toHaveLength(1)
    expect(calls.at(-1)?.init.headers['X-XSRF-TOKEN']).toBe('fresh')
  })

  it('takes a new cookie on 419 and sends the call again, once', async () => {
    const { user, calls } = setup([{ status: 419, text: '' }, { body: { data: 'ok' } }])
    await expect(user.post('/x', {})).resolves.toEqual({ data: 'ok' })
    expect(calls.map((call) => call.url.split('.test')[1])).toEqual(['/api/v1/x', '/sanctum/csrf-cookie', '/api/v1/x'])
    expect(calls[2]?.init.headers['X-XSRF-TOKEN']).toBe('fresh')

    const again = setup([{ status: 419, text: '' }, { status: 419, text: '' }])
    expect((await caught(again.user.post('/x', {}))).code).toBe('csrf_token_mismatch')
  })
})

describe('the workspace of a call', () => {
  it('stays the same when the call is sent again after 419', async () => {
    let current = 'ws-1'
    const { workspace, calls } = setup([{ status: 419, text: '' }, { body: { data: 'ok' } }], { workspaceId: () => current, events: { response: () => (current = 'ws-2') } })
    await workspace.post('/transactions', {})
    expect(calls.filter((call) => call.url.endsWith('/transactions')).map((call) => call.init.headers['X-Workspace-Id'])).toEqual(['ws-1', 'ws-1'])
  })

  it('can be pinned by the caller, and never appears on a call without one', async () => {
    const { user, workspace, calls } = setup()
    await workspace.get('/me/ui-prefs', { workspaceId: 'ws-9' })
    await user.get('/me', { workspaceId: 'ws-9' })
    expect(calls[0]?.init.headers['X-Workspace-Id']).toBe('ws-9')
    expect(calls[1]?.init.headers).not.toHaveProperty('X-Workspace-Id')
  })
})

describe('the check before a write', () => {
  it('runs before writes only, and again before the second attempt', async () => {
    const beforeWrite = vi.fn(async () => undefined)
    const { user, workspace } = setup([{}, {}, { status: 419, text: '' }, {}], { beforeWrite })
    await user.get('/me')
    await user.patch('/me', {})
    await workspace.post('/x', {})
    expect(beforeWrite.mock.calls).toEqual([[{ tenant: false, retried: false }], [{ tenant: true, retried: false }], [{ tenant: true, retried: true }]])
  })

  it('stops the write by rejecting, and leaves out calls a guest makes or that change the session', async () => {
    const { user, calls } = setup([], { beforeWrite: () => Promise.reject(new Error('somebody else')) })
    await expect(user.patch('/me', {})).rejects.toThrow('somebody else')
    expect(calls).toHaveLength(0)
    await user.post('/auth/login', {}, { guest: true })
    await user.delete('/impersonation', { changesSession: true })
    expect(calls).toHaveLength(2)
  })
})

describe('errors', () => {
  it('maps the error shape, with the fields of a validation error', async () => {
    const { user } = setup([failure(422, 'validation_failed', { fields: { email: ['Taken.'], name: 'Required.' } })])
    const error = await caught(user.post('/auth/register', {}))
    expect(error).toMatchObject({ status: 422, code: 'validation_failed', message: 'Sentence from the API.' })
    expect(error.fields).toEqual({ email: ['Taken.'], name: ['Required.'] })
  })

  it('reads how long to wait from 429', async () => {
    const { user } = setup([failure(429, 'rate_limited', { retry_after: 41.2 }), failure(429, 'quota_exceeded', { metric: 'members' })])
    expect((await caught(user.get('/x'))).retryAfter).toBe(42)
    expect((await caught(user.get('/x'))).retryAfter).toBeNull()
  })

  it('falls back to the status for an answer that is not the error shape', async () => {
    const { user } = setup([{ status: 502, text: '<html>' }, { status: 404, text: '' }])
    expect(await caught(user.get('/x'))).toMatchObject({ status: 502, code: 'server_error' })
    expect(await caught(user.get('/x'))).toMatchObject({ status: 404, code: 'not_found' })
  })

  it('treats a page instead of JSON as a failure', async () => {
    const { user } = setup([{ text: '<!DOCTYPE html>' }])
    expect((await caught(user.get('/me'))).code).toBe('invalid_response')
  })

  it('reports no network, and lets a cancelled call through as it is', async () => {
    const error = vi.fn()
    const client = (cause: unknown) =>
      createApiClients({ baseURL: '', locale: () => 'en', workspaceId: () => null, events: { error }, fetch: () => Promise.reject(cause), cookie: () => 'x' }).user
    expect(await caught(client(new TypeError('Failed to fetch')).get('/x'))).toMatchObject({ status: 0, code: 'network_error' })
    expect(error).toHaveBeenCalledTimes(1)
    await expect(client(new DOMException('stop', 'AbortError')).get('/x')).rejects.toMatchObject({ name: 'AbortError' })
    expect(error).toHaveBeenCalledTimes(1)
  })
})

describe('events', () => {
  it('tells when a session ended, except on calls a guest may make', async () => {
    const unauthenticated = vi.fn()
    const { user } = setup([failure(401, 'unauthenticated'), failure(401, 'unauthenticated')], { events: { unauthenticated } })
    await caught(user.get('/me', { guest: true }))
    expect(unauthenticated).not.toHaveBeenCalled()
    await caught(user.get('/me/devices'))
    expect(unauthenticated).toHaveBeenCalledOnce()
  })

  it('tells when a module was switched off or paused, and not for other refusals', async () => {
    const moduleDisabled = vi.fn()
    const { workspace } = setup([failure(403, 'forbidden'), failure(503, 'maintenance'), failure(403, 'module_disabled'), failure(503, 'module_paused')], { events: { moduleDisabled } })
    await caught(workspace.get('/x'))
    await caught(workspace.get('/x'))
    expect(moduleDisabled).not.toHaveBeenCalled()
    await caught(workspace.get('/x'))
    expect(moduleDisabled).toHaveBeenCalledOnce()
    await caught(workspace.get('/x'))
    expect(moduleDisabled).toHaveBeenCalledTimes(2)
  })

  it('tells when something of a workspace was saved, and not for reading, a refusal or what is about the user', async () => {
    const saved = vi.fn()
    const { user, workspace } = setup([{ status: 200, text: '{}' }, failure(422, 'validation_failed'), { status: 200, text: '{}' }, { status: 204 }], { events: { saved } })
    await workspace.get('/x')
    await caught(workspace.post('/x'))
    await user.post('/x')
    expect(saved).not.toHaveBeenCalled()
    await workspace.delete('/x')
    expect(saved).toHaveBeenCalledOnce()
  })

  it('hands over every response, failed ones included', async () => {
    const seen: (string | null)[] = []
    const { user } = setup([{ headers: { 'X-Impersonation': 'active' } }, { status: 500, text: '' }], {
      events: { response: (response) => seen.push(response.headers.get('X-Impersonation')) },
    })
    await user.get('/x')
    await caught(user.get('/x'))
    expect(seen).toEqual(['active', null])
  })
})
