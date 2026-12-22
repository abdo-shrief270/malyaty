import type { ApiData, User, Workspace, WorkspaceType } from '~/types/api'

export interface CreateWorkspaceInput {
  type: WorkspaceType
  name: string
  base_currency?: string | null
  country?: string | null
  timezone?: string | null
  locale?: string | null
}

let loading: Promise<void> | null = null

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
 * The workspaces of the signed-in user and the one the app works in (contracts/openapi/tenancy.yaml).
 * The current workspace is what useWorkspaceApi() sends as `X-Workspace-Id`; it is remembered per user in this
 * browser, falling back to `user.last_workspace_id` and then to the first workspace.
 */
export function useWorkspaces() {
  const api = useApi()
  const capabilities = useCapabilities()
  // The same state useSession() owns; read here without calling it, since useSession() builds on this composable.
  const sessionUser = useState<User | null>('session:user', () => null)
  const list = useState<Workspace[]>('workspaces:list', () => [])
  const currentId = useState<string | null>('workspaces:current', () => null)
  const loaded = useState<boolean>('workspaces:loaded', () => false)
  const error = useState<unknown>('workspaces:error', () => null)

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

  /** Loads the list once. A failure is kept in `error` for the layout to show; it does not throw. */
  function load(force = false): Promise<void> {
    if (loaded.value && !force) return Promise.resolve()
    loading ??= api
      .get<ApiData<Workspace[]>>('/me/workspaces')
      .then(({ data }) => {
        list.value = data
        loaded.value = true
        error.value = null
        pickCurrent()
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
   * The API refused the current workspace (`403 workspace_forbidden`): the member was removed or suspended, or the
   * workspace was closed. Loads the list again and, when it is no longer there, opens another one.
   */
  async function recheck(): Promise<void> {
    const refused = currentId.value
    if (!refused || !loaded.value) return
    await load(true)
    if (error.value || currentId.value === refused) return
    capabilities.reset()
    if (currentId.value) await capabilities.refresh()
  }

  /** Makes another workspace the current one and refetches capabilities for it (docs/04, section 3). */
  async function switchTo(id: string): Promise<void> {
    if (!list.value.some((workspace) => workspace.id === id)) return
    if (id !== currentId.value) {
      capabilities.reset()
      select(id)
    }
    await capabilities.refresh()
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

  /** Takes a workspace off the list (deleted, or the user left it) and opens another one if there is any. */
  async function remove(id: string): Promise<void> {
    list.value = list.value.filter((workspace) => workspace.id !== id)
    if (currentId.value !== id) return
    capabilities.reset()
    select(list.value[0]?.id ?? null)
    if (currentId.value) await capabilities.refresh()
  }

  return { list, current, currentId, loaded, error, load, recheck, switchTo, create, upsert, remove, reset }
}
