import type { AuthResult, Capabilities, User, Workspace } from '~/types/api'
import * as data from '../fixtures/data'

// The API, played by the fixtures: routes, the signed-in user and the error shape of the contract, nothing more.
// Component tests put it behind `fetch` (mountWithApi), end-to-end tests behind page.route (tests/e2e/support.ts).

export interface FakeRequest {
  method: string
  /** Without the `/api/v1` prefix. */
  path: string
  query: URLSearchParams
  /** Lower-case names. */
  headers: Record<string, string>
  body: Record<string, unknown> | null
}

export interface FakeResponse {
  status?: number
  body?: unknown
  headers?: Record<string, string>
}

export type FakeHandler = (request: FakeRequest, params: string[]) => FakeResponse

export const ok = (body: unknown): FakeResponse => ({ status: 200, body })
export const noContent = (): FakeResponse => ({ status: 204 })
export const fail = (status: number, code: string, details: Record<string, unknown> = {}, message = `API message for ${code}`): FakeResponse => ({
  status,
  body: { error: { code, message, details } },
})

export const signedIn = (user: User): AuthResult => ({ two_factor_required: false, challenge: null, user, token: null, device: null })
export const challenged = (challenge = 'challenge-1'): AuthResult => ({ two_factor_required: true, challenge, user: null, token: null, device: null })

export class FakeApi {
  readonly requests: FakeRequest[] = []
  user: User | null = null
  workspaces: Workspace[] = [data.personal, data.shop]
  capabilities: Record<string, Capabilities> = {
    [data.ids.personal]: data.emptyCapabilities,
    [data.ids.shop]: data.fullCapabilities,
  }

  /** Added to every answer (the impersonation headers). */
  headers: Record<string, string> = {}

  private handlers: { method: string; pattern: RegExp; handler: FakeHandler }[] = []

  constructor(user: User | null = data.user) {
    this.user = user
    const member = (answer: FakeHandler): FakeHandler => (request, params) => {
      if (!this.user) return fail(401, 'unauthenticated')
      return this.workspaces.some((workspace) => workspace.id === request.headers['x-workspace-id']) ? answer(request, params) : fail(403, 'workspace_forbidden')
    }
    const auth = (answer: FakeHandler): FakeHandler => (request, params) => (this.user ? answer(request, params) : fail(401, 'unauthenticated'))

    this.on('GET', '/me', auth(() => ok({ data: this.user })))
    this.on('PATCH', '/me', auth(({ body }) => {
      const { password: _password, current_password: _current, ...profile } = body ?? {}
      this.user = { ...this.user, ...profile } as User
      return ok({ data: this.user })
    }))
    this.on('POST', '/auth/login', () => {
      this.user ??= data.user
      return ok({ data: signedIn(this.user) })
    })
    this.on('POST', '/auth/register', ({ body }) => {
      this.user = { ...data.user, name: String(body?.name), email: String(body?.email), email_verified: false }
      return { status: 201, body: { data: signedIn(this.user) } }
    })
    this.on('POST', '/auth/logout', () => {
      this.user = null
      return noContent()
    })
    this.on('POST', '/auth/email/resend', auth(noContent))
    this.on('POST', '/auth/password/forgot', noContent)
    this.on('POST', '/auth/password/reset', noContent)
    this.on('GET', '/me/devices', auth(() => ok({ data: data.devices })))
    this.on('GET', '/me/data-export', auth(() => ok({ data: null })))
    this.on('GET', '/me/deletion', auth(() => ok({ data: data.accountDeletion })))
    this.on('GET', '/me/workspaces', auth(() => ok({ data: this.workspaces })))
    this.on('GET', '/me/capabilities', member(({ headers }) => ok(this.capabilities[headers['x-workspace-id'] ?? ''])))
    this.on('GET', '/me/ui-prefs', member(() => ok({ data: data.uiPrefs })))
    this.on('PUT', '/me/ui-prefs', member(({ body }) => ok({ data: { ...data.uiPrefs, ...body } })))
    this.on('GET', '/workspaces/*', member((_request, [id]) => ok({ data: this.workspaces.find((workspace) => workspace.id === id) })))
    this.on('GET', '/members', member(() => ok({ data: data.members, meta: { next_cursor: null } })))
    this.on('GET', '/roles', member(() => ok({ data: data.roles })))
    this.on('GET', '/roles/*', member((_request, [id]) => {
      const role = data.roles.find((item) => item.id === id)
      return role ? ok({ data: role }) : fail(404, 'not_found')
    }))
    this.on('GET', '/permissions', member(() => ok({ data: data.permissions })))
    this.on('GET', '/modules', member(() => ok({ data: data.modules })))
    this.on('GET', '/usage', member(() => ok(data.usage)))
    this.on('GET', '/activity', member(() => ok({ data: data.activity, meta: { next_cursor: null } })))
    this.on('GET', '/invites/*', () => ok({ data: data.invitation }))
    this.on('GET', '/impersonation', auth(() => (this.headers['X-Impersonation'] ? ok({ data: data.impersonation }) : fail(404, 'not_impersonating'))))
  }

  /** Adds or replaces a route; `*` stands for one path segment. The last one added wins. */
  on(method: string, path: string, handler: FakeHandler | FakeResponse): this {
    const pattern = new RegExp(`^${path.replaceAll('*', '([^/]+)')}$`)
    this.handlers.unshift({ method, pattern, handler: typeof handler === 'function' ? handler : () => handler })
    return this
  }

  handle(method: string, url: string, headers: Record<string, string>, rawBody: string | null): Required<FakeResponse> {
    const { pathname, searchParams } = new URL(url, 'http://localhost')
    if (pathname === '/sanctum/csrf-cookie') return { status: 204, body: undefined, headers: {} }

    const request: FakeRequest = {
      method,
      path: pathname.replace(/^\/api\/v1/, ''),
      query: searchParams,
      headers: Object.fromEntries(Object.entries(headers).map(([name, value]) => [name.toLowerCase(), value])),
      body: rawBody ? (JSON.parse(rawBody) as Record<string, unknown>) : null,
    }
    this.requests.push(request)
    for (const { method: wanted, pattern, handler } of this.handlers) {
      const match = wanted === method ? pattern.exec(request.path) : null
      if (match) {
        const answer = handler(request, match.slice(1))
        return { status: answer.status ?? 200, body: answer.body, headers: { ...this.headers, ...answer.headers } }
      }
    }
    return { ...fail(404, 'not_found', {}, `No fake route for ${method} ${request.path}`), headers: this.headers } as Required<FakeResponse>
  }

  /** The requests to one route, oldest first. */
  calls(method: string, path: string): FakeRequest[] {
    return this.requests.filter((request) => request.method === method && request.path === path)
  }
}
