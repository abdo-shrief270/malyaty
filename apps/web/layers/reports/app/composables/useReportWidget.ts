import type { DashboardAnswer, MonthSummary, TopCategories } from '../types/reports'

/** The widgets of this layer. Their data comes in one answer of GET /dashboard. */
interface ReportWidgets {
  month_summary: MonthSummary
  top_categories: TopCategories
}
export type ReportWidgetKey = keyof ReportWidgets
const ours: ReportWidgetKey[] = ['month_summary', 'top_categories']

// Of several requests for a widget only the newest may write. Emptied with the state, so a late answer finds itself old.
const newest = new Map<string, number>()
let calls = 0
let mounted = 0
let queued: Promise<void> | null = null

const useWidgetState = () => ({
  data: useState<Partial<ReportWidgets>>('reports:widgets', () => ({})),
  failures: useState<Partial<Record<ReportWidgetKey, boolean>>>('reports:widget-failures', () => ({})),
})

/** What empties it, for registerStateReset() in the layer's plugin. */
export function useReportWidgetsReset(): () => void {
  const { data, failures } = useWidgetState()
  return () => {
    newest.clear()
    queued = null
    data.value = {}
    failures.value = {}
  }
}

/**
 * The data of one widget of this layer on the home page. The first one on the page asks for all of them that are there;
 * when a balance changes they are asked for again behind the numbers on screen. A widget the API has no data for has
 * failed, alone; retry() asks for the ones that did. Nothing is kept when the home page is left.
 */
export function useReportWidget<K extends ReportWidgetKey>(key: K) {
  const api = useWorkspaceApi()
  const { capabilities } = useCapabilities()
  const { currentId } = useWorkspaces()
  const accounts = useAccounts()
  const { data, failures } = useWidgetState()
  const reset = useReportWidgetsReset()

  const there = (): ReportWidgetKey[] => ours.filter((item) => item === key || capabilities.value?.widgets.some((widget) => widget.key === item))

  async function ask(keys: ReportWidgetKey[]): Promise<void> {
    if (!keys.length) return
    const call = ++calls
    for (const item of keys) newest.set(item, call)
    let answer: Partial<Record<string, unknown>> = {}
    try {
      const { widgets } = await api.get<DashboardAnswer>('/dashboard', { workspaceId: currentId.value, query: { keys: keys.join(',') } })
      answer = Object.fromEntries(widgets.map((widget) => [widget.key, widget.data]))
    } catch {
      // Every one of them failed.
    }
    for (const item of keys) {
      if (newest.get(item) !== call) continue
      newest.delete(item)
      // Numbers from before a change are wrong ones: a failure takes their place.
      data.value = { ...data.value, [item]: answer[item] ?? undefined }
      failures.value = { ...failures.value, [item]: !answer[item] }
    }
  }

  function retry(): void {
    const failed = there().filter((item) => failures.value[item])
    failures.value = {}
    void ask(failed)
    // The button went away: the focus stays with the card.
    void keepFocus(`[data-widget="${key}"] [tabindex="-1"]`)
  }

  /** Both widgets notice a change at the same moment. */
  function refresh(): void {
    queued ??= nextTick().then(() => {
      queued = null
      if (mounted) void ask(there())
    })
  }
  watch(
    () => accounts.list.value?.map((account) => `${account.id} ${account.current_balance.amount}`).join() ?? null,
    (now, before) => now !== null && before !== null && refresh(),
  )

  onMounted(() => {
    mounted += 1
    if (!data.value[key] && !failures.value[key] && !newest.has(key)) void ask(there().filter((item) => !data.value[item] && !newest.has(item)))
  })
  onBeforeUnmount(() => {
    mounted -= 1
    if (!mounted) reset()
  })

  return { data: computed(() => (data.value[key] ?? null) as ReportWidgets[K] | null), failed: computed(() => !!failures.value[key]), retry }
}
