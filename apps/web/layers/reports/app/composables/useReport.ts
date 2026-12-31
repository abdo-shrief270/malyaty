import type { ApiData } from '~/types/api'
import type { ReportFilters } from './useReportFilters'

/** One report (GET /reports/<view>), loaded again when its period or filters change. */
export function useReport<T>(view: string, of: ReportFilters) {
  const api = useWorkspaceApi()
  // Of this view: the address already names the next one while this one is still on screen.
  const text = computed((before?: string) => (of.view.value === view ? JSON.stringify(of.query.value) : (before ?? '')))
  return useLoad(async () => (await api.get<ApiData<T>>(`/reports/${view}`, { query: of.query.value })).data, { watch: [text] })
}
