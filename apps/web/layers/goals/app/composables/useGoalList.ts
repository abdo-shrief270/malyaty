import type { ApiPage } from '~/types/api'
import type { Goal, GoalStatus } from '../types/goals'

/** The goals of the workspace, the nearest day first. It starts over when the statuses change. */
export function useGoalList(statuses: () => readonly GoalStatus[]) {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  const text = computed(() => statuses().join(','))
  return withQuietReload(
    useCursorList<Goal>((cursor) => (can('goals.view') ? api.get<ApiPage<Goal>>('/goals', { query: { cursor, limit: 100, filter: { status: text.value } } }) : Promise.resolve({ data: [], meta: { next_cursor: null } })), { watch: [text] }),
  )
}
