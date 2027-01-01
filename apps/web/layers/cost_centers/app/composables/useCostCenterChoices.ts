import type { ApiPage } from '~/types/api'
import type { CostCenter } from '../types/cost-centers'

/** The cars and other things that take new records, all of them, for a field to choose one. Nothing for who may not see them. */
export function useCostCenterChoices() {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  const { currentId } = useWorkspaces()
  return useLoad<CostCenter[]>(async () => {
    const workspaceId = currentId.value
    const found: CostCenter[] = []
    let cursor: string | null = null
    if (!can('cost_centers.view')) return found
    do {
      const page: ApiPage<CostCenter> = await api.get('/cost-centers', { workspaceId, query: { cursor, limit: 100, filter: { is_archived: 'false' } } })
      found.push(...page.data)
      cursor = page.meta.next_cursor
    } while (cursor)
    return found
  })
}
