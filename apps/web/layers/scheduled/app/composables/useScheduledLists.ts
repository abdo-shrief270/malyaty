import type { ApiPage } from '~/types/api'
import type { ScheduledDirection, ScheduledItem, ScheduledOccurrence } from '../types/scheduled'

/** What GET /scheduled-occurrences takes. */
export interface OccurrenceQuery {
  sort?: 'due_on' | '-due_on'
  limit?: number
  filter: { scheduled_item_id?: string; status?: string; due_on?: { from?: string; to?: string } }
}

/** The same list, asked for again after a change with what is on screen left there until the answer comes. */
function quietly<T extends { pending: Ref<boolean>; reload: () => Promise<void> }>(list: T) {
  const isQuiet = ref(false)
  async function reloadQuietly(): Promise<void> {
    isQuiet.value = true
    await list.reload()
    isQuiet.value = false
  }
  return { ...list, pending: computed(() => list.pending.value && !isQuiet.value), reloadQuietly }
}

const nothing = { data: [], meta: { next_cursor: null } }

/** What repeats, one way, the next one first. Without `scheduled.view` it asks nothing. */
export function useScheduledItems(direction: ScheduledDirection) {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  return quietly(useCursorList<ScheduledItem>((cursor) => (can('scheduled.view') ? api.get<ApiPage<ScheduledItem>>('/scheduled-items', { query: { filter: { direction }, cursor, limit: 50 } }) : Promise.resolve(nothing))))
}

/** The days of the items, page by page. It starts over when the query changes. */
export function useOccurrences(query: () => OccurrenceQuery) {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  const text = computed(() => JSON.stringify(query()))
  return quietly(useCursorList<ScheduledOccurrence>(
    (cursor) => {
      const { limit = 25, ...rest } = query()
      return can('scheduled.view') ? api.get<ApiPage<ScheduledOccurrence>>('/scheduled-occurrences', { query: { ...rest, cursor, limit } }) : Promise.resolve(nothing)
    },
    { watch: [text] },
  ))
}
