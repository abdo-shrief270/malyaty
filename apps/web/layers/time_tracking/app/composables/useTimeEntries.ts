import type { TimeEntry, TimeFilter, TimePage, TimeTotals } from '../types/time'

/** Time worked, the latest day first, page by page. It starts over when the filter changes. */
export function useTimeList(filter: () => TimeFilter) {
  const api = useWorkspaceApi()
  const text = computed(() => JSON.stringify(filter()))
  return withQuietReload(useCursorList<TimeEntry>((cursor) => api.get<TimePage>('/time-entries', { query: { cursor, limit: 50, filter: { ...filter() } } }), { watch: [text] }))
}

/** What GET /time-entries adds up over everything a filter matches, and the hours that can go on an invoice. */
export function useTimeTotals() {
  const api = useWorkspaceApi()

  const totalsOf = async (filter: TimeFilter): Promise<TimeTotals> => (await api.get<TimePage>('/time-entries', { query: { limit: 1, filter: { ...filter } } })).meta.totals

  /** All of it, page by page: the API says of each entry for which project it was, and adds up nothing by project. */
  async function unbilled(filter: Pick<TimeFilter, 'project_id'> = {}): Promise<TimeEntry[]> {
    const found: TimeEntry[] = []
    let cursor: string | null = null
    do {
      const page: TimePage = await api.get<TimePage>('/time-entries', { query: { cursor, limit: 100, filter: { ...filter, billable: 'true', invoiced: 'false' } } })
      found.push(...page.data)
      cursor = page.meta.next_cursor
    } while (cursor)
    return found
  }

  return { totalsOf, unbilled }
}
