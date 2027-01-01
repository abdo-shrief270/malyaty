import type { Capabilities, ModuleState } from '~/types/api'

export type CapabilitiesStatus = 'idle' | 'loading' | 'ready' | 'error'

// One request per workspace at a time; a second caller waits for the first.
let inFlight: { workspaceId: string; request: Promise<void> } | null = null
// Only the newest request may write: an older answer can predate a change the newer one was sent for.
let latest = 0

// While a feature is paused, nobody tells the app that it works again: it asks, at most this often.
const RECHECK_AFTER = 60_000
// What was answered less than this ago needs no second question from the page that is shown because of it.
const JUST_ASKED = 1000

/**
 * `GET /me/capabilities` for the current workspace: the only source navigation, dashboard widgets, quick actions,
 * optional form fields and permission checks are built from (CLAUDE.md rule 6). No code asks whether a module
 * exists by its key; it renders what this answer gives.
 *
 *   const { can, field } = useCapabilities()
 *   can('tenancy.manage')            // show or hide a control
 *   field('transaction.project')     // an optional form field (read-only visible when the record has a value)
 */
export function useCapabilities() {
  const api = useWorkspaceApi()
  // Owned by useWorkspaces(), which builds on this composable; read here as plain state.
  const workspaceId = useState<string | null>('workspaces:current', () => null)
  const capabilities = useState<Capabilities | null>('capabilities:data', () => null)
  const status = useState<CapabilitiesStatus>('capabilities:status', () => 'idle')
  const error = useState<unknown>('capabilities:error', () => null)
  // A paused module whose page stays open because something typed in it is not saved: set by usePausedPage().
  const kept = useState<string | null>('capabilities:kept', () => null)
  // A module that took something although it is paused in the capabilities we have: it works until the next answer.
  const proved = useState<string | null>('capabilities:proved', () => null)
  const askedAt = useState<number>('capabilities:asked-at', () => 0)

  function reset(): void {
    capabilities.value = null
    status.value = 'idle'
    error.value = null
    proved.value = null
  }

  /**
   * Fetches the capabilities of the current workspace. Called on workspace switch, after modules or UI preferences
   * change, and by the API client on `403 module_disabled` and `503 module_paused`. Does not throw: `status` and `error` tell.
   *
   * Pass `fresh` after changing something the answer depends on, so a request that was already on its way is not
   * taken for the new state. With `quiet` nobody hears that it failed while there is something to show.
   */
  function refresh(options: { fresh?: boolean; quiet?: boolean } = {}): Promise<void> {
    const forWorkspace = workspaceId.value
    if (!forWorkspace) {
      reset()
      return Promise.resolve()
    }
    // Before joining a request that is on its way: reset() may have been called since it was sent.
    if (!capabilities.value) status.value = 'loading'
    if (!options.fresh && inFlight?.workspaceId === forWorkspace) return inFlight.request

    const call = ++latest
    askedAt.value = Date.now()
    const request = api
      .get<Capabilities>('/me/capabilities', { workspaceId: forWorkspace })
      .then((data) => {
        // The user switched again while this was on its way: the answer belongs to the other workspace.
        if (call !== latest || workspaceId.value !== forWorkspace) return
        capabilities.value = data
        proved.value = null
        askedAt.value = Date.now()
        status.value = 'ready'
        error.value = null
      })
      .catch((cause: unknown) => {
        if (call !== latest || workspaceId.value !== forWorkspace) return
        if (!options.quiet || !capabilities.value) error.value = cause
        // Keep what is on screen when a refetch fails; only a first load has nothing to show.
        if (!capabilities.value) status.value = 'error'
      })
      .finally(() => {
        if (inFlight?.request === request) inFlight = null
      })
    inFlight = { workspaceId: forWorkspace, request }
    return request
  }

  /**
   * Asks again while a feature is paused for everybody, so that it comes back by itself: with another page, and when the
   * tab is looked at again. `now` is for the page that says so itself: it asks unless it was answered a moment ago.
   */
  function recheckPaused(options: { now?: boolean } = {}): void {
    if (!Object.values(capabilities.value?.modules ?? {}).some((module) => module.reason === 'paused')) return
    if (inFlight && inFlight.workspaceId === workspaceId.value) return
    if (Date.now() - askedAt.value >= (options.now ? JUST_ASKED : RECHECK_AFTER)) void refresh({ fresh: true, quiet: true })
  }

  /** Something was saved (plugins/api.ts). On a page that was kept open for that, its feature works again. */
  function noteSaved(): void {
    if (!kept.value) return
    proved.value = kept.value
    void refresh({ fresh: true })
  }

  /**
   * True when the member holds the permission key and its module is on in the workspace. A role keeps the permissions of a
   * module that is switched off, but the API refuses its routes then (`module_disabled`). A module the member only hid for
   * themselves still works. Decide by this, never by the role's name.
   *
   * A page that stays open although its module was paused (usePausedPage()) keeps its answers, and so its form.
   */
  function can(permission: string): boolean {
    if (!capabilities.value?.permissions.includes(permission)) return false
    const module = permission.split('.')[0]!
    const state = moduleState(module)
    if ((module === kept.value || module === proved.value) && state === 'unavailable') return true
    return state !== 'available' && state !== 'unavailable'
  }

  /** True when the optional form field is on (`fields` in capabilities). */
  function field(key: string): boolean {
    return capabilities.value?.fields[key] === true
  }

  function moduleState(key: string): ModuleState | null {
    return capabilities.value?.modules[key]?.state ?? null
  }

  return { capabilities, status, error, refresh, recheckPaused, noteSaved, reset, can, field, moduleState }
}
