import type { ApiData } from '~/types/api'
import type { Category, CategoryInput } from '../types/categories'

// One request per workspace at a time; a second caller waits for the first.
let inFlight: { workspaceId: string; request: Promise<void> } | null = null
// Only the newest request may write: an older answer can predate a change.
let latest = 0
// Other members add and change categories: a list older than this is asked for again where somebody chooses from it.
const FRESH_FOR = 5 * 60_000

const useCategoriesState = () => ({
  list: useState<Category[] | null>('categories:list', () => null),
  failure: useState<unknown>('categories:failure', () => null),
  loadedAt: useState<number>('categories:loaded-at', () => 0),
})

/** What empties the shared list, for registerStateReset() in the layer's plugin. */
export function useCategoriesReset(): () => void {
  const { list, failure } = useCategoriesState()
  return () => {
    latest += 1
    inFlight = null
    list.value = null
    failure.value = null
  }
}

/**
 * The categories of the open workspace (GET /categories: one list, not paged), loaded once and shared by every screen
 * and picker, and emptied when the workspace or the user changes.
 *
 *   const categories = useCategories()
 *   onMounted(categories.load)          // nothing to do when they are there; refresh() asks the API again
 *   categories.freshen()                // before somebody chooses: asks again behind a list that is minutes old
 *   categories.list.value               // null until loaded, archived ones included
 *   categories.find(row.category_id)    // the category of a record: its name, icon and colour
 *
 * Every change goes through here, so the list everybody shows is never stale. A change that fails throws the ApiError.
 */
export function useCategories() {
  const api = useWorkspaceApi()
  const { currentId } = useWorkspaces()
  const { can } = useCapabilities()
  const { list, failure, loadedAt } = useCategoriesState()

  const canView = computed(() => can('categories.view'))
  /** Why there is nothing to show. A later refresh that fails keeps what is on screen and says nothing. */
  const error = computed(() => (list.value ? null : failure.value))
  const pending = computed(() => canView.value && !list.value && !failure.value)
  const byId = computed(() => new Map((list.value ?? []).map((category) => [category.id, category])))
  const find = (id: string | null | undefined): Category | null => (id ? (byId.value.get(id) ?? null) : null)

  /** Asks the API again. Does not throw: `error` tells. */
  function refresh(): Promise<void> {
    const workspaceId = currentId.value
    if (!workspaceId || !canView.value) return Promise.resolve()
    const call = ++latest
    const current = () => call === latest && currentId.value === workspaceId
    failure.value = null
    const request = api
      .get<ApiData<Category[]>>('/categories', { workspaceId })
      .then(({ data }) => {
        if (!current()) return
        list.value = data
        loadedAt.value = Date.now()
      })
      .catch((cause: unknown) => {
        if (current()) failure.value = cause
      })
      .finally(() => {
        if (inFlight?.request === request) inFlight = null
      })
    inFlight = { workspaceId, request }
    return request
  }

  function load(): Promise<void> {
    if (list.value) return Promise.resolve()
    return inFlight && inFlight.workspaceId === currentId.value ? inFlight.request : refresh()
  }

  /** Loads the list, or a newer one behind the one that is shown when that was loaded a while ago. */
  function freshen(): Promise<void> {
    if (list.value && !inFlight && Date.now() - loadedAt.value >= FRESH_FOR) return refresh()
    return load()
  }

  /** For other layers, after something they did may have changed a category. Asks for nothing when nobody has the list. */
  function changedElsewhere(): Promise<void> {
    return list.value || inFlight ? refresh() : Promise.resolve()
  }

  /** Replaces what the list has of these categories, and adds the ones it does not have. */
  function put(changed: Category[]): void {
    const next = new Map((list.value ?? []).map((category) => [category.id, category]))
    for (const category of changed) next.set(category.id, category)
    list.value = [...next.values()]
  }

  /**
   * Sends a change, shows it at once and then asks for the list again: a change can reach other categories (archiving
   * takes the ones inside along, a move changes the order, `can` follows).
   */
  async function change<T>(send: (options: { workspaceId: string | null }) => Promise<T>, apply: (result: T) => void): Promise<T> {
    const workspaceId = currentId.value
    try {
      const result = await send({ workspaceId })
      if (currentId.value === workspaceId) {
        if (list.value) apply(result)
        void refresh()
      }
      return result
    } catch (cause) {
      // Not found, refused because of its state, or made without us hearing of it: the list on screen is behind.
      const behind = isAnswerLost(cause) || (isApiError(cause) && [404, 409].includes(cause.status))
      if (behind && currentId.value === workspaceId) void refresh()
      throw cause
    }
  }

  const create = (input: Partial<CategoryInput>): Promise<Category> =>
    change(
      async (options) => (await api.post<ApiData<Category>>('/categories', input, options)).data,
      (category) => put([category]),
    )

  const update = (id: string, input: Partial<CategoryInput>): Promise<Category> =>
    change(
      async (options) => (await api.patch<ApiData<Category>>(`/categories/${id}`, input, options)).data,
      (category) => put([category]),
    )

  /** Archiving takes the ones inside along; restoring brings back only this one. */
  const setArchived = (id: string, archived: boolean): Promise<Category> =>
    change(
      async (options) => (await api.patch<ApiData<Category>>(`/categories/${id}`, { is_archived: archived }, options)).data,
      (category) => put([category, ...(archived ? (list.value ?? []).filter((item) => item.parent_id === id).map((item) => ({ ...item, is_archived: true })) : [])]),
    )

  const remove = (id: string) =>
    change(
      async (options) => {
        await api.delete(`/categories/${id}`, options)
      },
      () => {
        list.value = (list.value ?? []).filter((category) => category.id !== id)
      },
    )

  /** Shows a group in this order without telling the API; useCategoryOrder() does that. */
  function arrange(ids: string[]): void {
    latest += 1
    list.value = (list.value ?? []).map((category) => (ids.includes(category.id) ? { ...category, sort: ids.indexOf(category.id) + 1 } : category))
  }

  return { list, error, pending, canView, find, load, freshen, changedElsewhere, refresh, create, update, setArchived, remove, arrange }
}
