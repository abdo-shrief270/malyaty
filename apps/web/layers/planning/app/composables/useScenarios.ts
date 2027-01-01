import type { ApiData } from '~/types/api'
import type { Scenario, ScenarioView } from '../types/planning'

/**
 * What the member tried and kept, each with what it comes to in these months, and the balance day by day with the one that
 * is chosen. Without the right to see them there is nothing and nothing is asked for.
 *
 *   const scenarios = useScenarios(() => filters.scenario, () => months.value)
 *   scenarios.view.value      // null until there is an answer for the one that is chosen now
 */
export function useScenarios(chosenId: () => string, months: () => number) {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()

  // Each answer is the forecast, so it takes what that takes.
  const canView = computed(() => can('planning.view') && can('forecast.view') && can('accounts.view'))
  const list = useRecord<Scenario[]>(async () => (canView.value ? (await api.get<ApiData<Scenario[]>>('/scenarios', { query: { months: months() } })).data : []))
  const chosen = computed(() => list.data.value?.find((scenario) => scenario.id === chosenId()) ?? null)

  const answer = shallowRef<{ of: string; data: ScenarioView } | null>(null)
  const failed = ref(false)
  const wanted = computed(() => (chosen.value ? `/scenarios/${chosen.value.id}/forecast?months=${months()}` : null))
  let calls = 0
  async function look(): Promise<void> {
    const call = ++calls
    const of = wanted.value
    failed.value = false
    if (!of) return
    try {
      const { data } = await api.get<ApiData<ScenarioView>>(of)
      if (call === calls) answer.value = { of, data }
    } catch {
      if (call !== calls) return
      answer.value = null
      failed.value = true
    }
  }
  watch(wanted, () => void look())
  watch(months, () => void list.refresh())
  const view = computed(() => (answer.value?.of === wanted.value ? (answer.value?.data ?? null) : null))

  /** After something that the numbers depend on. */
  async function refresh(): Promise<void> {
    if (canView.value) await Promise.all([list.refresh(), look()])
  }

  return { canView, list, chosen, view, failed, retry: look, refresh }
}
export type Scenarios = ReturnType<typeof useScenarios>
