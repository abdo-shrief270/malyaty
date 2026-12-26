import type { Category } from '../types/categories'

/**
 * Moving categories up and down. The new order shows at once and is saved behind it: one request at a time, and of
 * several quick moves in a group only the last order is sent. When saving fails the list goes back to what the API has.
 */
export function useCategoryOrder() {
  const { t } = useI18n()
  const api = useWorkspaceApi()
  const { currentId } = useWorkspaces()
  const categories = useCategories()
  const toasts = useToasts()
  const describe = useApiErrorMessage()

  const waiting = new Map<string, string[]>()
  let saving = false

  async function save(workspaceId: string | null): Promise<void> {
    saving = true
    try {
      for (let next = [...waiting][0]; next; next = [...waiting][0]) {
        waiting.delete(next[0])
        await api.post('/categories/reorder', { ids: next[1] }, { workspaceId })
      }
    } catch (cause) {
      waiting.clear()
      // The API wants the whole group: somebody added, moved or removed a category meanwhile.
      toasts.error(isApiError(cause) && cause.is('validation_failed') ? t('categories.order.stale') : describe(cause))
    } finally {
      saving = false
      if (currentId.value === workspaceId) void categories.refresh()
    }
  }

  /** `shown` are the ids on screen. False when there is nothing to move past. */
  function move(category: Category, shown: string[], step: -1 | 1): boolean {
    const group = categoryGroup(categories.list.value ?? [], category).map((item) => item.id)
    const order = movedOrder(group, shown, category.id, step)
    if (!order) return false
    categories.arrange(order)
    waiting.set(category.parent_id ?? category.kind, order)
    if (!saving) void save(currentId.value)
    return true
  }

  return { move }
}
