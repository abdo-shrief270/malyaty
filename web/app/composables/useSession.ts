import type { ApiData, AuthResult, TwoFactorCodeInput, User } from '~/types/api'
import type { ApiError } from '~/utils/api-client'

export type SessionStatus = 'unknown' | 'guest' | 'user'

export interface RegisterInput {
  name: string
  email: string
  password: string
  locale?: string
  timezone?: string
}

// One "who am I" request at a time, shared by every caller (the middleware of several pages, the layouts).
let probe: Promise<User | null> | null = null

/**
 * The signed-in user and the ways in and out (contracts/openapi/auth.yaml). The session itself is Sanctum's
 * cookie; this is what the web app knows about it.
 *
 * Any signed-in area uses it, /app and /admin alike: protect a page with `definePageMeta({ middleware: 'auth' })`
 * and read `useSession().user`.
 */
export function useSession() {
  const nuxtApp = useNuxtApp()
  const api = useApi()
  const workspaces = useWorkspaces()
  const capabilities = useCapabilities()
  const impersonation = useImpersonation()
  const toasts = useToasts()
  const user = useState<User | null>('session:user', () => null)
  const status = useState<SessionStatus>('session:status', () => 'unknown')

  function establish(next: User): void {
    user.value = next
    status.value = 'user'
  }

  /** Forget the user and everything that was loaded for them. */
  function clear(): void {
    user.value = null
    status.value = 'guest'
    workspaces.reset()
    capabilities.reset()
  }

  /** Somebody signed in: nothing of an earlier user may stay. */
  function begin(next: User): void {
    workspaces.reset()
    capabilities.reset()
    // The "support session ran out" notice belongs to the session before this one.
    impersonation.reset()
    establish(next)
  }

  /**
   * Asks the API who is signed in, once. Answers null for a guest. Throws when the API cannot be reached, so a
   * network failure is not mistaken for "signed out".
   */
  function load(force = false): Promise<User | null> {
    if (status.value !== 'unknown' && !force) return Promise.resolve(user.value)
    probe ??= api
      .get<ApiData<User>>('/me', { guest: true })
      .then(({ data }) => {
        establish(data)
        return data
      })
      .catch((error: unknown) => {
        if (!isApiError(error) || error.status !== 401) throw error
        if (error.code === 'impersonation_expired') impersonation.markExpired()
        clear()
        return null
      })
      .finally(() => {
        probe = null
      })
    return probe
  }

  /** Step one of sign-in. With `two_factor_required` the caller goes on with answerChallenge(). */
  async function login(input: { email: string; password: string; remember?: boolean }): Promise<AuthResult> {
    const { data } = await api.post<ApiData<AuthResult>>('/auth/login', input, { guest: true })
    if (!data.two_factor_required && data.user) begin(data.user)
    return data
  }

  /** Step two of sign-in: a code from the authenticator app, or a recovery code. */
  async function answerChallenge(challenge: string, input: TwoFactorCodeInput): Promise<AuthResult> {
    const { data } = await api.post<ApiData<AuthResult>>('/auth/2fa/challenge', { ...input, challenge }, { guest: true })
    if (data.user) begin(data.user)
    return data
  }

  /** Creates the account; the answer signs the browser in. */
  async function register(input: RegisterInput): Promise<AuthResult> {
    const { data } = await api.post<ApiData<AuthResult>>('/auth/register', input, { guest: true })
    if (data.user) begin(data.user)
    return data
  }

  /** Signs out and leaves for the sign-in screen with a full page load (see utils/navigation.ts). */
  async function logout(): Promise<void> {
    try {
      await api.post('/auth/logout', undefined, { guest: true })
    } catch (error) {
      // Already signed out is as good as signed out; anything else must not look like success.
      if (!isApiError(error) || error.status !== 401) throw error
    }
    clear()
    hardNavigate(nuxtApp.$localePath('/auth/sign-in'))
  }

  /** Called by the API client on a 401 where a session was expected. */
  function expire(error: ApiError): void {
    if (error.code === 'impersonation_expired') {
      // Not an ordinary sign-out: the banner explains and offers the way back to the admin panel.
      impersonation.markExpired()
      return
    }
    // The API signs an expired impersonation out, so calls after the first one get a plain 401: the banner is
    // already on screen and leaving the page would hide what happened.
    if (impersonation.state.value.expired) return
    // Several calls of one screen fail together; the first one handles it.
    if (status.value !== 'user') return
    clear()
    const route = nuxtApp.$router.currentRoute.value
    toasts.push(nuxtApp.$i18n.t('auth.session_ended'), 'attention')
    if (/^(\/[a-z]{2})?\/auth(\/|$)/.test(route.path)) return
    void nuxtApp.$router.push(nuxtApp.$localePath({ path: '/auth/sign-in', query: { redirect: route.fullPath } }))
  }

  return { user, status, load, login, answerChallenge, register, logout, expire, establish, clear }
}
