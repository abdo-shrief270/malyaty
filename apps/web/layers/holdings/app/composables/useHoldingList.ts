import type { ApiPage } from '~/types/api'
import type { Holding, HoldingType } from '../types/holdings'

/** What is owned, by name: all of it or of one type, or what was sold or came to its end. It starts over when that changes. */
export function useHoldingList(filter: () => { type?: HoldingType; isArchived: boolean }) {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  const query = computed(() => ({ type: filter().type, is_archived: filter().isArchived ? 'true' : undefined }))
  return withQuietReload(
    useCursorList<Holding>((cursor) => (can('holdings.view') ? api.get<ApiPage<Holding>>('/holdings', { query: { cursor, limit: 50, filter: query.value } }) : Promise.resolve({ data: [], meta: { next_cursor: null } })), {
      watch: [() => JSON.stringify(query.value)],
    }),
  )
}
