import type { ApiData, ImpersonationInfo } from '~/types/api'

export interface ImpersonationState {
  /** Support staff is acting as a user in this browser session. */
  active: boolean
  /** ISO 8601 UTC, from the `X-Impersonation-Expires-At` header. */
  expiresAt: string | null
  /** Who is viewed and by whom, from GET /impersonation. */
  info: ImpersonationInfo | null
  /** The impersonation ran out (`401 impersonation_expired`, or the clock reached `expiresAt`). */
  expired: boolean
}

let infoRequest: Promise<void> | null = null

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
  const toasts = useToasts()
  const state = useState<ImpersonationState>('impersonation', () => ({ active: false, expiresAt: null, info: null, expired: false }))
  // Moved forward by the banner once a second while it is on screen.
  const now = useState<number>('impersonation:now', () => Date.now())

  const secondsLeft = computed<number | null>(() => {
    if (!state.value.active || !state.value.expiresAt) return null
    const end = Date.parse(state.value.expiresAt)
    return Number.isNaN(end) ? null : Math.max(0, Math.floor((end - now.value) / 1000))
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
        // 404: the session is not impersonated (any more). Other failures leave the banner without the names.
        if (isApiError(error) && error.status === 404) reset()
      })
      .finally(() => {
        infoRequest = null
      })
    return infoRequest
  }

  /** Called by the API client with every response. */
  function observe(response: Response): void {
    if (response.headers.get('X-Impersonation') === 'active') {
      const expiresAt = response.headers.get('X-Impersonation-Expires-At') ?? state.value.expiresAt
      if (!state.value.active || state.value.expiresAt !== expiresAt || state.value.expired) {
        state.value = { ...state.value, active: true, expired: false, expiresAt }
      }
      if (!state.value.info) void loadInfo()
    } else if (response.ok && state.value.active) {
      // A good answer without the header: the session is the admin's own again, or an ordinary user's.
      reset()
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
      await api.delete('/impersonation')
    } catch (error) {
      // 404 not_impersonating: it ended elsewhere (another tab). 401 impersonation_expired: the time ran out while
      // the button was pressed, and the banner now says so.
      if (isApiError(error) && error.code === 'impersonation_expired') return
      if (!isApiError(error) || error.status !== 404) throw error
    }
    leave()
  }

  /** Back to the admin panel, where the admin signs in again if their own session ended too. */
  function leave(): void {
    reset()
    hardNavigate(nuxtApp.$localePath('/admin'))
  }

  return { state, now, secondsLeft, observe, loadInfo, markExpired, refused, end, leave, reset }
}
