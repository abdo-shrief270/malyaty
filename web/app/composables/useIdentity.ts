import type { ApiData, User } from '~/types/api'

let check: { asOf: number; request: Promise<void> } | null = null
// The session is trusted while nothing happened that could have changed it: `doubts` counts what did, `settled` is
// the count at which the API last confirmed the user.
let doubts = 0
let settled = 0

/**
 * Whether the browser session still belongs to the user on screen. All tabs share one session cookie, so signing in
 * as somebody else, or starting or ending an impersonation, in another tab changes who this tab acts as while it
 * still shows the user it loaded. When that happened the page loads again from the start.
 *
 * It is asked (GET /me) when the tab comes back to the front, when the impersonation headers change by surprise,
 * after `403 workspace_forbidden`, and before writes: see beforeWrite().
 */
export function useIdentity() {
  const api = useApi()
  // The same state useSession() owns; read here without calling it, since useSession() builds on this composable.
  const user = useState<User | null>('session:user', () => null)

  /** Something happened that may have changed the session: the next write waits for confirm(). */
  function doubt(): void {
    doubts += 1
  }

  /**
   * Asks the API who is signed in. Resolves when it is still the user on screen, or when nobody was loaded yet.
   * Rejects when it is somebody else (`identity_changed`, and the page loads again) and when the API gave no answer.
   */
  function confirm(): Promise<void> {
    const expected = user.value?.id
    if (!expected) return Promise.resolve()
    if (check?.asOf === doubts) return check.request

    const asOf = doubts
    const request = api
      .get<ApiData<User>>('/me')
      .then(({ data }) => {
        const loaded = user.value?.id
        if (loaded === data.id) {
          settled = Math.max(settled, asOf)
          return
        }
        // When this tab signed in or out itself meanwhile, it is up to date; only the call that waited is not.
        if (loaded === expected) hardReload()
        throw new ApiError(0, 'identity_changed', '')
      })
      .finally(() => {
        if (check?.request === request) check = null
      })
    check = { asOf, request }
    return request
  }

  /**
   * The API client calls this before every write. Writes on the user themself (profile, password, second factor,
   * devices) always ask first. Tenant writes ask only when there is a reason to doubt, such as the tab having been
   * in the background, so everyday work costs no extra call.
   */
  function beforeWrite(call: { tenant: boolean; retried: boolean }): Promise<void> {
    return call.tenant && !call.retried && settled === doubts ? Promise.resolve() : confirm()
  }

  return { doubt, confirm, beforeWrite }
}
