import type { Due, DuePage, DueTotals } from '../types/contacts'

/** What GET /dues takes; see /packages/contracts/openapi/contacts.yaml. */
export interface DueQuery {
  sort?: string
  filter: { contact_id?: string; direction?: string; kind?: string; status?: string; overdue?: string; due_on?: { from?: string; to?: string } }
}

/** Dues, page by page, with their totals. It starts over when the query changes. Without `dues.view` it asks nothing. */
export function useDueList(query: () => DueQuery) {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  /** Of everything that matches, as the API adds it up; null until that is known. */
  const totals = shallowRef<DueTotals | null>(null)
  let calls = 0

  async function page(cursor: string | null) {
    if (!can('dues.view')) return { data: [], meta: { next_cursor: null } }
    const call = cursor ? calls : ++calls
    if (!cursor) totals.value = null
    const answer = await api.get<DuePage>('/dues', { query: { ...query(), cursor, limit: 25 } })
    if (call === calls) totals.value = answer.meta.totals
    return answer
  }

  const text = computed(() => JSON.stringify(query()))
  return { ...useCursorList<Due>(page, { watch: [text] }), totals }
}
