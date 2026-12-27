import type { QueryValue } from '~/utils/api-client'
import type { ReportInterval, ReportView } from '../types/reports'
import type { CategoryKind } from '#layers/categories/app/types/categories'

const views = ['by-category', 'trend', 'cash-flow'] as const satisfies readonly ReportView[]
const intervals = ['month', 'week'] as const satisfies readonly ReportInterval[]
const types = ['expense', 'income'] as const satisfies readonly CategoryKind[]
/** By their names in the address, which are those of the list of transactions where that has the same. */
const names = ['view', 'period', 'from', 'to', 'interval', 'type', 'account', 'contact', 'tag', 'category'] as const
const narrowing = ['account', 'contact', 'tag', 'category'] as const
export type ReportNarrowing = (typeof narrowing)[number]

const isId = (value: string): boolean => /^[0-9a-z]{26}$/i.test(value)

/**
 * What the page of reports shows: the view, the period and the filters, all in the address. Whatever there is no value of
 * its kind counts as not there. The cash flow has the filter of the account only: the others stay in the address for the
 * views that have them.
 */
export function useReportFilters() {
  const { filters } = useQueryFilters(names)
  const categories = useCategories()
  const { today } = useExchangeRates()

  const view = computed<ReportView>(() => oneOf(filters.view, views) ?? 'by-category')
  // Month by month says little about one month.
  const period = computed<ReportPeriodKey>(() => oneOf(filters.period, reportPeriods) ?? (view.value === 'trend' ? 'last-12-months' : 'this-month'))
  const interval = computed<ReportInterval>(() => oneOf(filters.interval, intervals) ?? 'month')

  const id = (key: ReportNarrowing): string | undefined => (isId(filters[key]) ? filters[key] : undefined)
  const set = computed(() => narrowing.filter((key) => id(key)))
  /** The ones the view has, and the ones it leaves out. */
  const used = computed(() => set.value.filter((key) => view.value !== 'cash-flow' || key === 'account'))
  const unused = computed(() => set.value.filter((key) => !used.value.includes(key)))
  const narrowed = computed<Partial<Record<ReportNarrowing, string>>>(() => Object.fromEntries(used.value.map((key) => [key, id(key)])))

  /** Of the category somebody chose; undefined without one, and while its kind is not known. */
  const categoryKind = computed<CategoryKind | undefined>(() => categories.find(narrowed.value.category)?.kind)
  /** By category: income or expenses, as somebody chose or as the category says, which is how the API decides too. */
  const type = computed<CategoryKind>(() => oneOf(filters.type, types) ?? categoryKind.value ?? 'expense')

  const problem = computed(() => (period.value === 'days' ? daysProblem(filters.from, filters.to) : null))
  /** Without days it is the current month, which the API knows best. */
  const query = computed<Record<string, QueryValue>>(() => {
    const days = period.value === 'this-month' ? {} : period.value === 'days' ? { from: filters.from, to: filters.to } : periodDays(period.value, today.value)
    return {
      ...days,
      ...(view.value === 'by-category' ? { type: oneOf(filters.type, types) } : { interval: interval.value }),
      filter: Object.fromEntries(used.value.map((key) => [`${key}_id`, id(key)])),
    }
  })

  /** Own days start with the ones on screen. */
  function setPeriod(value: ReportPeriodKey): void {
    if (value === 'days' && period.value !== 'days') {
      const { from, to } = periodDays(period.value, today.value)
      filters.from = from
      filters.to = to
    } else if (value !== 'days') filters.from = filters.to = ''
    filters.period = value
  }

  function setType(value: CategoryKind): void {
    filters.type = value
    const kind = categories.find(filters.category)?.kind
    if (kind && kind !== value) filters.category = ''
  }

  function setCategory(value: string | null): void {
    filters.category = value ?? ''
    const kind = categories.find(value)?.kind
    if (kind && filters.type && filters.type !== kind) filters.type = ''
  }

  function clear(): void {
    for (const key of narrowing) filters[key] = ''
  }

  return { filters, view, period, interval, type, categoryKind, narrowed, used, unused, problem, query, today, setPeriod, setType, setCategory, clear }
}

export type ReportFilters = ReturnType<typeof useReportFilters>
