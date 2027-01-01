import type { ApiData, Persona, User, Workspace, WorkspaceType } from '~/types/api'

export interface CreateWorkspaceInput {
  type: WorkspaceType
  persona?: Persona
  name: string
  base_currency?: string | null
  country?: string | null
  timezone?: string | null
  locale?: string | null
}

let loading: Promise<void> | null = null
let rechecking: Promise<void> | null = null

const storageKey = (userId: string): string => `current-workspace:${userId}`

function remembered(userId: string): string | null {
  try {
    return window.localStorage.getItem(storageKey(userId))
  } catch {
    return null
  }
}

function remember(userId: string, workspaceId: string | null): void {
  try {
    if (workspaceId) window.localStorage.setItem(storageKey(userId), workspaceId)
    else window.localStorage.removeItem(storageKey(userId))
  } catch {
    // Storage is blocked (private mode): the choice lasts for this visit only.
  }
}

/**
 * The workspaces of the signed-in user and the one the app works in (packages/contracts/openapi/tenancy.yaml).
 * The current workspace is what useWorkspaceApi() sends as `X-Workspace-Id`; it is remembered per user in this
 * browser, falling back to `user.last_workspace_id` and then to the first workspace.
 */
export function useWorkspaces() {
  const nuxtApp = useNuxtApp()
  const api = useApi()
  const capabilities = useCapabilities()
  const identity = useIdentity()
  // The same state useSession() owns; read here without calling it, since useSession() builds on this composable.
  const sessionUser = useState<User | null>('session:user', () => null)
  const list = useState<Workspace[]>('workspaces:list', () => [])
  const currentId = useState<string | null>('workspaces:current', () => null)
  const loaded = useState<boolean>('workspaces:loaded', () => false)
  const error = useState<unknown>('workspaces:error', () => null)
  /** The app is on its way to another workspace: the layout keeps the page that was open off the screen. */
  const moving = useState<boolean>('workspaces:moving', () => false)

  const current = computed<Workspace | null>(() => list.value.find((workspace) => workspace.id === currentId.value) ?? null)

  function reset(): void {
    list.value = []
    currentId.value = null
    loaded.value = false
    error.value = null
  }

  function select(id: string | null): void {
    currentId.value = id
    const user = sessionUser.value
    if (user && import.meta.client) remember(user.id, id)
  }

  function pickCurrent(): void {
    const user = sessionUser.value
    const has = (id: string | null | undefined): id is string => !!id && list.value.some((workspace) => workspace.id === id)
    const wanted = [currentId.value, user && import.meta.client ? remembered(user.id) : null, user?.last_workspace_id]
    select(wanted.find(has) ?? list.value[0]?.id ?? null)
  }

  /** Makes another workspace the current one. Nothing that was loaded for the one before may stay. */
  function change(id: string | null): void {
    capabilities.reset()
    select(id)
    resetLayerState('workspace')
  }

  /**
   * Runs a change of workspace and opens Home, or `instead` in place of the page that is open. The page that was open belongs to the workspace before, so it goes
   * off the screen first: rendered again with the new capabilities, it would ask for its record in the wrong place.
   */
  async function goHome(action: () => Promise<void>, instead?: string): Promise<void> {
    moving.value = true
    try {
      await action()
      const home = nuxtApp.$localePath(currentId.value ? '/app' : welcomePath())
      await nuxtApp.runWithContext(() => (instead ? navigateTo(instead, { replace: true }) : navigateTo(home)))
    } finally {
      moving.value = false
    }
  }

  /** The workspace that was open is not in the list any more, and pickCurrent() took another one. */
  async function moveOn(): Promise<void> {
    change(currentId.value)
    // Without any workspace left the layout leads on.
    if (!currentId.value) return
    const path = nuxtApp.$router.currentRoute.value.path
    // A page about the user stays, with whatever is being typed there.
    if (barePath(path).startsWith('/app') && !isAccountPath(path)) await goHome(() => capabilities.refresh())
    else await capabilities.refresh()
  }

  /**
   * Loads the list once. A failure is kept in `error` for the layout to show; it does not throw. When the
   * workspace that was open is gone from the list, another one opens.
   */
  function load(force = false): Promise<void> {
    if (loaded.value && !force) return Promise.resolve()
    loading ??= api
      .get<ApiData<Workspace[]>>('/me/workspaces')
      .then(({ data }) => {
        const before = currentId.value
        list.value = data
        loaded.value = true
        error.value = null
        pickCurrent()
        if (before && before !== currentId.value) void moveOn()
      })
      .catch((cause: unknown) => {
        error.value = cause
      })
      .finally(() => {
        loading = null
      })
    return loading
  }

  /**
   * The API refused the current workspace (`403 workspace_forbidden`): somebody else signed in to this browser, the
   * member was removed or suspended, or the workspace was closed. Makes sure who is signed in, then loads the list
   * again. The calls of one screen fail together and share one recheck.
   */
  function recheck(): Promise<void> {
    if (!currentId.value || !loaded.value) return Promise.resolve()
    identity.doubt()
    rechecking ??= identity
      .confirm()
      .then(
        () => load(true),
        // Somebody else (the page loads again), or no answer: the next refusal asks again.
        () => undefined,
      )
      .finally(() => {
        rechecking = null
      })
    return rechecking
  }

  /**
   * Makes another workspace the current one and refetches capabilities for it (docs/04, section 3). The caller
   * decides where to go; open() is the same with Home.
   */
  async function switchTo(id: string): Promise<void> {
    if (!list.value.some((workspace) => workspace.id === id)) return
    if (id !== currentId.value) change(id)
    await capabilities.refresh()
  }

  /**
   * Switches to another workspace and opens its Home. With `instead`, a path with its language prefix, that page of the
   * workspace takes the place of the one that is open. Only for a workspace of the list.
   */
  async function open(id: string, instead?: string): Promise<void> {
    if (id !== currentId.value) await goHome(() => switchTo(id), instead)
  }

  /** Adds a workspace to the list or replaces the copy it has (after a rename, after accepting an invitation). */
  function upsert(workspace: Workspace): void {
    const at = list.value.findIndex((item) => item.id === workspace.id)
    list.value = at === -1 ? [...list.value, workspace] : list.value.map((item) => (item.id === workspace.id ? workspace : item))
  }

  /** Creates a workspace, which the user then owns, and opens it. */
  async function create(input: CreateWorkspaceInput): Promise<Workspace> {
    const { data } = await api.post<ApiData<Workspace>>('/workspaces', input)
    upsert(data)
    await switchTo(data.id)
    return data
  }

  /** Takes a workspace off the list (deleted, or the user left it) and opens another one, or the page to create one. */
  async function remove(id: string): Promise<void> {
    list.value = list.value.filter((workspace) => workspace.id !== id)
    if (currentId.value !== id) return
    await goHome(async () => {
      change(list.value[0]?.id ?? null)
      if (currentId.value) await capabilities.refresh()
    })
  }

  return { list, current, currentId, loaded, error, moving, load, recheck, switchTo, open, create, upsert, remove, reset }
}
