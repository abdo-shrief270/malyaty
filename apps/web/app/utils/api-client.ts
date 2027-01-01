// The HTTP client of the web app, free of Nuxt so it can be tested on its own. `plugins/api.ts` wires it to the
// session, the current workspace and the locale; pages and layers reach it through useApi() and useWorkspaceApi().
//
// What it takes care of (docs/03-api.md, "Conventions"):
//   - Sanctum cookie session: credentials on every call, the CSRF cookie before the first write, X-XSRF-TOKEN
//   - X-Workspace-Id on tenant calls and only there
//   - Accept-Language from the active locale
//   - the error shape `{ error: { code, message, details } }` as an ApiError
//   - 401 (the session ended), 403 module_disabled and 503 module_paused (capabilities are stale) and 429 as events for the app

export type QueryValue = string | number | boolean | null | undefined | QueryValue[] | { [key: string]: QueryValue }

export interface ApiRequestOptions {
  method?: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'
  /** Nested objects become bracket keys: `{ filter: { status: 'active' } }` is `filter[status]=active`. */
  query?: Record<string, QueryValue>
  /** Sent as JSON. */
  body?: unknown
  headers?: Record<string, string>
  signal?: AbortSignal
  /**
   * A 401 on this call is an ordinary answer (the "who am I" probe, the sign-in forms), not the end of a session:
   * the `unauthenticated` event stays quiet.
   */
  guest?: boolean
  /** Tenant calls only: the workspace this call belongs to, for work of several calls. Default: the current one. */
  workspaceId?: string | null
  /**
   * This call hands the browser session to somebody else on purpose (start or end acting as a user, sign out), so
   * neither the check before a write nor the watch on the impersonation headers takes that for a surprise.
   */
  changesSession?: boolean
}

export interface ApiClient {
  request<T = unknown>(path: string, options?: ApiRequestOptions): Promise<T>
  get<T = unknown>(path: string, options?: Omit<ApiRequestOptions, 'method' | 'body'>): Promise<T>
  post<T = unknown>(path: string, body?: unknown, options?: Omit<ApiRequestOptions, 'method' | 'body'>): Promise<T>
  put<T = unknown>(path: string, body?: unknown, options?: Omit<ApiRequestOptions, 'method' | 'body'>): Promise<T>
  patch<T = unknown>(path: string, body?: unknown, options?: Omit<ApiRequestOptions, 'method' | 'body'>): Promise<T>
  delete<T = unknown>(path: string, options?: Omit<ApiRequestOptions, 'method'>): Promise<T>
}

export interface ApiClientEvents {
  /** Every answer of the API, before it is read: the place to watch response headers. */
  response?: (response: Response, options: ApiRequestOptions) => void
  /** 401 on a call that expected a session. */
  unauthenticated?: (error: ApiError) => void
  /** 403 module_disabled or 503 module_paused: the capabilities the UI was built from are out of date. */
  moduleDisabled?: (error: ApiError) => void
  /** A tenant call that changes something went through. Told before its caller goes on. */
  saved?: () => void
  /** Every failed call, after the events above. */
  error?: (error: ApiError) => void
}

export interface ApiClientConfig {
  /** Origin of the API, such as https://api.example.com. Empty means the same origin as the page. */
  baseURL: string
  /** Path every route lives under. */
  prefix?: string
  locale: () => string
  /** The current workspace, for the tenant client. */
  workspaceId: () => string | null
  /**
   * Runs before a call that changes something is sent, and stops it by rejecting: the place to make sure the
   * session still belongs to the user on screen. Skipped for `guest` and `changesSession` calls. `retried` is the
   * second attempt after 419, when the session is known to have changed.
   */
  beforeWrite?: (call: { tenant: boolean; retried: boolean }) => Promise<void>
  events?: ApiClientEvents
  /** Replaceable in tests. */
  fetch?: typeof fetch
  /** Reads a cookie of the page; replaceable in tests. */
  cookie?: (name: string) => string | null
}

/** A failed API call: the contract's `{ error: { code, message, details } }` plus the HTTP status. */
export class ApiError extends Error {
  readonly status: number
  readonly code: string
  readonly details: Record<string, unknown>

  constructor(status: number, code: string, message: string, details: Record<string, unknown> = {}) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.code = code
    this.details = details
  }

  /** Messages per field name of a `validation_failed` answer; empty for every other error. */
  get fields(): Record<string, string[]> {
    const fields = this.details.fields
    if (!fields || typeof fields !== 'object') return {}
    const result: Record<string, string[]> = {}
    for (const [name, messages] of Object.entries(fields as Record<string, unknown>)) {
      if (Array.isArray(messages)) result[name] = messages.map(String)
      else if (typeof messages === 'string') result[name] = [messages]
    }
    return result
  }

  /** Seconds to wait after `429 rate_limited`, when the API said so. */
  get retryAfter(): number | null {
    const seconds = Number(this.details.retry_after)
    return Number.isFinite(seconds) && seconds > 0 ? Math.ceil(seconds) : null
  }

  is(...codes: string[]): boolean {
    return codes.includes(this.code)
  }
}

export function isApiError(error: unknown): error is ApiError {
  return error instanceof ApiError
}

const fallbackCodes: Record<number, string> = {
  400: 'bad_request',
  401: 'unauthenticated',
  403: 'forbidden',
  404: 'not_found',
  409: 'conflict',
  419: 'csrf_token_mismatch',
  422: 'unprocessable',
  429: 'rate_limited',
  503: 'service_unavailable',
}

/** `{ filter: { status: 'active' }, limit: 25 }` to `filter[status]=active&limit=25`. Empty values are left out. */
export function buildQuery(query: Record<string, QueryValue> = {}): string {
  const params = new URLSearchParams()
  const add = (key: string, value: QueryValue): void => {
    if (value === null || value === undefined || value === '') return
    if (Array.isArray(value)) value.forEach((item) => add(`${key}[]`, item))
    else if (typeof value === 'object') Object.entries(value).forEach(([child, item]) => add(`${key}[${child}]`, item))
    else params.append(key, String(value))
  }
  Object.entries(query).forEach(([key, value]) => add(key, value))
  return params.toString()
}

function readDocumentCookie(name: string): string | null {
  if (typeof document === 'undefined') return null
  for (const part of document.cookie.split('; ')) {
    const at = part.indexOf('=')
    if (at > -1 && part.slice(0, at) === name) return decodeURIComponent(part.slice(at + 1))
  }
  return null
}

async function toApiError(response: Response): Promise<ApiError> {
  let body: unknown = null
  try {
    body = await response.json()
  } catch {
    // Not JSON (a proxy's error page): the status alone decides.
  }
  const error = (body as { error?: { code?: unknown; message?: unknown; details?: unknown } } | null)?.error
  const code = typeof error?.code === 'string' ? error.code : (fallbackCodes[response.status] ?? 'server_error')
  const message = typeof error?.message === 'string' ? error.message : ''
  const details = error?.details && typeof error.details === 'object' ? (error.details as Record<string, unknown>) : {}
  return new ApiError(response.status, code, message, details)
}

/**
 * Two clients over one configuration: `user` for routes that work on the signed-in user (no workspace header) and
 * `workspace` for tenant routes (X-Workspace-Id of the current workspace on every call).
 */
export function createApiClients(config: ApiClientConfig): { user: ApiClient; workspace: ApiClient } {
  const origin = config.baseURL.replace(/\/+$/, '')
  const prefix = config.prefix ?? '/api/v1'
  const readCookie = config.cookie ?? readDocumentCookie
  const events = config.events ?? {}
  // Looked up on each call so a test can replace the global after the client exists.
  const doFetch: typeof fetch = (input, init) => (config.fetch ?? globalThis.fetch)(input, init)

  let csrfRequest: Promise<void> | null = null

  // Laravel sets the XSRF-TOKEN cookie on this call; one request serves every write that waits for it.
  function fetchCsrfCookie(): Promise<void> {
    csrfRequest ??= doFetch(`${origin}/sanctum/csrf-cookie`, {
      credentials: 'include',
      headers: { Accept: 'application/json' },
    })
      .then(() => undefined)
      .finally(() => {
        csrfRequest = null
      })
    return csrfRequest
  }

  async function send<T>(tenant: boolean, path: string, options: ApiRequestOptions, retried = false): Promise<T> {
    const method = options.method ?? 'GET'
    const headers: Record<string, string> = {
      Accept: 'application/json',
      'Accept-Language': config.locale(),
      'X-Requested-With': 'XMLHttpRequest',
      ...options.headers,
    }

    // Read once per call: whatever is awaited below, the retry included, the call stays in this workspace.
    const workspaceId = tenant ? (options.workspaceId ?? config.workspaceId()) : null
    if (tenant) {
      // Without a workspace the API would answer 403 workspace_forbidden; say so without the round trip.
      if (!workspaceId) throw new ApiError(0, 'workspace_missing', '')
      headers['X-Workspace-Id'] = workspaceId
    }

    let body: string | undefined
    if (options.body !== undefined) {
      headers['Content-Type'] = 'application/json'
      body = JSON.stringify(options.body)
    }

    if (method !== 'GET') {
      if (!options.guest && !options.changesSession) await config.beforeWrite?.({ tenant, retried })
      if (!readCookie('XSRF-TOKEN')) await fetchCsrfCookie().catch(() => undefined)
      const token = readCookie('XSRF-TOKEN')
      if (token) headers['X-XSRF-TOKEN'] = token
    }

    const query = buildQuery(options.query)
    const url = `${origin}${prefix}${path.startsWith('/') ? path : `/${path}`}${query ? `?${query}` : ''}`

    let response: Response
    try {
      response = await doFetch(url, { method, headers, body, credentials: 'include', signal: options.signal })
    } catch (cause) {
      // A cancelled call is the caller's business, not a failure of the network.
      if ((cause as { name?: string } | null)?.name === 'AbortError') throw cause
      const error = new ApiError(0, 'network_error', '')
      events.error?.(error)
      throw error
    }

    events.response?.(response, options)

    // The CSRF cookie expired with the session lifetime: take a new one and send the call once more.
    if (response.status === 419 && !retried) {
      await fetchCsrfCookie().catch(() => undefined)
      return send<T>(tenant, path, { ...options, workspaceId }, true)
    }

    if (response.ok) {
      if (tenant && method !== 'GET') events.saved?.()
      if (response.status === 204) return undefined as T
      const text = await response.text()
      if (!text) return undefined as T
      try {
        return JSON.parse(text) as T
      } catch {
        // A page instead of the API's JSON: a wrong NUXT_PUBLIC_API_BASE, or a proxy answering for the API.
        const error = new ApiError(response.status, 'invalid_response', '')
        events.error?.(error)
        throw error
      }
    }

    const error = await toApiError(response)
    if (error.status === 401 && !options.guest) events.unauthenticated?.(error)
    if (error.is('module_disabled', 'module_paused')) events.moduleDisabled?.(error)
    events.error?.(error)
    throw error
  }

  const client = (tenant: boolean): ApiClient => ({
    request: (path, options = {}) => send(tenant, path, options),
    get: (path, options = {}) => send(tenant, path, { ...options, method: 'GET' }),
    post: (path, body, options = {}) => send(tenant, path, { ...options, method: 'POST', body }),
    put: (path, body, options = {}) => send(tenant, path, { ...options, method: 'PUT', body }),
    patch: (path, body, options = {}) => send(tenant, path, { ...options, method: 'PATCH', body }),
    delete: (path, options = {}) => send(tenant, path, { ...options, method: 'DELETE' }),
  })

  return { user: client(false), workspace: client(true) }
}
