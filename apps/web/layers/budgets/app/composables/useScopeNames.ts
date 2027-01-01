import type { ApiPage } from '~/types/api'

/** What a limit can be for, beside a category. The names of both come from their own endpoints. */
export type BudgetScope = 'project' | 'cost_center'
const sources = {
  project: { path: '/projects', permission: 'projects.view' },
  cost_center: { path: '/cost-centers', permission: 'cost_centers.view' },
} as const satisfies Record<BudgetScope, { path: string; permission: string }>

/**
 * The names of the projects, or of the cost centers, that have a budget: a budget knows only their ids. `nameOf()` is null until the
 * answer is there, and for one that is gone.
 */
export function useScopeNames(scope: BudgetScope, ids: () => string[]) {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  const { currentId } = useWorkspaces()
  const stillHere = useStillHere()
  const names = shallowRef<ReadonlyMap<string, string>>(new Map())
  const failed = ref(false)
  const { path, permission } = sources[scope]

  async function load(): Promise<void> {
    const missing = new Set(ids().filter((id) => !names.value.has(id)))
    if (!missing.size || !can(permission)) return
    const workspaceId = currentId.value
    failed.value = false
    try {
      let cursor: string | null = null
      do {
        const page: ApiPage<{ id: string; name: string }> = await api.get(path, { workspaceId, query: { cursor, limit: 100 } })
        if (!stillHere()) return
        names.value = new Map([...names.value, ...page.data.map((one) => [one.id, one.name] as const)])
        for (const one of page.data) missing.delete(one.id)
        cursor = page.meta.next_cursor
      } while (cursor && missing.size)
    } catch {
      failed.value = true
    }
  }
  watch(() => ids().join(), () => void load(), { immediate: true })

  const know = (one: { id: string; name: string }): void => void (names.value = new Map([...names.value, [one.id, one.name]]))
  return { nameOf: (id: string): string | null => names.value.get(id) ?? null, failed, know }
}
