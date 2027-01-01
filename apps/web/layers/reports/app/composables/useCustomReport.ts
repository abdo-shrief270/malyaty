import type { ApiData } from '~/types/api'
import type { CustomQuestion, CustomReport, CustomShow, ReportGroup } from '../types/reports'

const shows = ['spending', 'income', 'flow'] as const satisfies readonly CustomShow[]

/** The report somebody puts together (POST /reports/custom). What was chosen is in the address; without it, this year's spending by category. */
export function useCustomReport() {
  const api = useWorkspaceApi()
  const { locale } = useI18n()
  const { can } = useCapabilities()
  const { filters } = useQueryFilters(['show', 'by', 'from', 'to', 'account'] as const)
  const { today } = useExchangeRates()

  // What the API names it names in the language of the request.
  const groups = useLoad(async () => (can('reports.view') ? (await api.get<ApiData<ReportGroup[]>>('/reports/groups')).data : null), { watch: [locale] })
  const show = computed<CustomShow>(() => oneOf(filters.show, shows) ?? 'spending')
  /** One that the workspace has switched off since is not there any more. */
  const by = computed(() => groups.data.value?.find((group) => group.key === filters.by)?.key ?? 'category')
  const year = computed(() => periodDays('this-year', today.value))
  const from = computed({ get: () => filters.from || year.value.from, set: (day: string) => (filters.from = day) })
  const to = computed({ get: () => filters.to || year.value.to, set: (day: string) => (filters.to = day) })
  const problem = computed(() => daysProblem(from.value, to.value))

  /** Null while there is nothing to ask. */
  const question = computed<CustomQuestion | null>(() =>
    groups.data.value && !problem.value
      ? { show: show.value, by: by.value, from: from.value, to: to.value, filter: /^[0-9a-z]{26}$/i.test(filters.account) ? { account_id: filters.account } : {} }
      : null,
  )
  const text = computed(() => `${locale.value} ${JSON.stringify(question.value)}`)
  const answer = useLoad(async () => (question.value ? (await api.post<ApiData<CustomReport>>('/reports/custom', question.value)).data : null), { watch: [text] })

  return {
    filters,
    show,
    by,
    from,
    to,
    problem,
    question,
    groups: groups.data,
    report: answer.data,
    error: computed(() => groups.error.value ?? answer.error.value),
    pending: computed(() => groups.pending.value || answer.pending.value),
    reload: () => (groups.error.value ? groups.reload() : answer.reload()),
  }
}
