import type { ApiData, ImpersonationInfo } from '~/types/api'

export interface ImpersonationState {
  /** Support staff is acting as a user in this browser session. */
  active: boolean
  /** ISO 8601 UTC, from the `X-Impersonation-Expires-At` header. */
  expiresAt: string | null
  /** Who is viewed and by whom, from GET /impersonation. */
  info: ImpersonationInfo | null
  /** The impersonation ran out, by the API's word (`401`), never by this computer's clock. */
  expired: boolean
}

let infoRequest: Promise<void> | null = null
// At zero on this clock the API is asked; while it says "still running" it is asked again this often.
const ASK_EVERY = 10_000
let askAgainAt = 0

/**
 * Impersonation: support staff acting as a user, started from the admin panel. One place for everything the web
 * app knows about it, for the shell's banner and for the admin layer alike.
 *
 * The contract (fixed with the admin API track):
 *   - while a session is impersonated, every API response carries `X-Impersonation: active` and
 *     `X-Impersonation-Expires-At: <ISO 8601 UTC>`; the API client hands each response to observe()
 *   - GET /impersonation answers `{ data: { user, admin, started_at, expires_at } }`, or 404 when not impersonated
 *   - DELETE /impersonation (204) ends it and gives the session back to the admin: end() then opens /admin
 *   - `403 impersonation_forbidden` refuses an action while impersonating; `401 impersonation_expired` means the
 *     time ran out
 */
export function useImpersonation() {
  const nuxtApp = useNuxtApp()
  const api = useApi()
  const identity = useIdentity()
  const toasts = useToasts()
  const state = useState<ImpersonationState>('impersonation', () => ({ active: false, expiresAt: null, info: null, expired: false }))
  // Moved forward by the banner once a second while it is on screen.
  const now = useState<number>('impersonation:now', () => Date.now())
  // How far the API's clock is ahead of this one, from the `Date` header. A browser shows that header only when the
  // API is on this origin or exposes it (CORS); without it this clock is all there is.
  const clockOffset = useState<number>('impersonation:clock-offset', () => 0)

  /** By the API's clock where it is known. 0 while the API says it still runs: this clock is wrong. */
  const secondsLeft = computed<number | null>(() => {
    if (!state.value.active || !state.value.expiresAt) return null
    const end = Date.parse(state.value.expiresAt)
    return Number.isNaN(end) ? null : Math.max(0, Math.floor((end - now.value - clockOffset.value) / 1000))
  })

  function reset(): void {
    state.value = { active: false, expiresAt: null, info: null, expired: false }
  }

  function loadInfo(): Promise<void> {
    infoRequest ??= api
      .get<ApiData<ImpersonationInfo>>('/impersonation', { guest: true })
      .then(({ data }) => {
        if (!state.value.active) return
        state.value = { ...state.value, info: data, expiresAt: data.expires_at }
      })
      .catch((error: unknown) => {
        // Other failures leave the banner as it is.
        if (!isApiError(error) || !state.value.active) return
        if (error.status === 401) markExpired()
        if (error.status === 404) ended()
      })
      .finally(() => {
        infoRequest = null
      })
    return infoRequest
  }

  /** Who the session belongs to may have changed without this tab doing it. */
  function suspect(): void {
    identity.doubt()
    void identity.confirm().catch(() => undefined)
  }

  /** It ended somewhere else (another tab): the session is the admin's own again. */
  function ended(): void {
    reset()
    suspect()
  }

  /** Called every second by the banner once the countdown is at zero. */
  function askWhetherOver(): void {
    if (Date.now() < askAgainAt) return
    askAgainAt = Date.now() + ASK_EVERY
    void loadInfo()
  }

  /** Called by the API client with every response. `expected`: the call itself starts or ends an impersonation. */
  function observe(response: Response, expected = false): void {
    if (response.headers.get('X-Impersonation') === 'active') {
      const surprise = !state.value.active && !expected
      const serverTime = Date.parse(response.headers.get('Date') ?? '')
      // The header counts in whole seconds: smaller differences are noise.
      if (!Number.isNaN(serverTime) && Math.abs(serverTime - Date.now() - clockOffset.value) > 2000) clockOffset.value = serverTime - Date.now()
      const expiresAt = response.headers.get('X-Impersonation-Expires-At') ?? state.value.expiresAt
      if (!state.value.active || state.value.expiresAt !== expiresAt || state.value.expired) {
        state.value = { ...state.value, active: true, expired: false, expiresAt }
      }
      if (!state.value.info) void loadInfo()
      if (surprise) suspect()
    } else if (response.ok && state.value.active) {
      // A good answer without the header: the session is the admin's own again, or an ordinary user's.
      if (expected) reset()
      else ended()
    }
  }

  /** The impersonation ran out. The banner says so and offers the way back to the admin panel. */
  function markExpired(): void {
    state.value = { ...state.value, active: false, expired: true }
  }

  /** `403 impersonation_forbidden`: say clearly why the action did not happen. */
  function refused(): void {
    toasts.push(nuxtApp.$i18n.t('impersonation.forbidden'), 'attention', 10_000)
  }

  /** Ends the impersonation and returns to the admin panel with a full page load (the session changed hands). */
  async function end(): Promise<void> {
    try {
      await api.delete('/impersonation', { changesSession: true })
    } catch (error) {
      // 404 not_impersonating: it ended elsewhere (another tab). 401 impersonation_expired: the time ran out while
      // the button was pressed, and the banner now says so.
      if (isApiError(error) && error.code === 'impersonation_expired') return
      if (!isApiError(error) || error.status !== 404) throw error
    }
    toAdmin()
  }

  /**
   * Back to the admin panel after the time ran out. Ends the impersonation first all the same: the panel stays
   * closed to a session that still acts as a user. A refusal (401, 404) means that there is nothing left to end.
   */
  async function leave(): Promise<void> {
    try {
      await api.delete('/impersonation', { guest: true, changesSession: true })
    } catch (error) {
      if (!isApiError(error) || ![401, 404].includes(error.status)) throw error
    }
    toAdmin()
  }

  /** The admin signs in again there if their own session ended too. */
  function toAdmin(): void {
    reset()
    hardNavigate(nuxtApp.$localePath('/admin'))
  }

  return { state, now, secondsLeft, observe, loadInfo, askWhetherOver, markExpired, refused, end, leave, reset }
}
