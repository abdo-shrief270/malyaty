import type { RouteLocationRaw } from 'vue-router'
import type { QueryValue } from '~/utils/api-client'

/** The filters of the list, by their names in the address. */
export const transactionFilters = ['account', 'type', 'status', 'category', 'uncategorised', 'tag', 'contact', 'project', 'cost_center', 'branch', 'department', 'from', 'to', 'currency', 'min', 'max'] as const
export type TransactionFilter = (typeof transactionFilters)[number]

const useSearch = () => useState<string>('transactions:search', () => '')
/** The filters the list had last, for the way back to it. */
const useListQuery = () => useState<Record<string, string>>('transactions:list-query', () => ({}))

/** What empties them, for registerStateReset() in the layer's plugin. */
export function useTransactionListReset(): () => void {
  const [search, query] = [useSearch(), useListQuery()]
  return () => {
    search.value = ''
    query.value = {}
  }
}

/** The address of the list, as it was when somebody opened a transaction from it. */
export function useTransactionsLink(): ComputedRef<string> {
  const localePath = useLocalePath()
  const query = useListQuery()
  return computed(() => localePath({ path: '/app/transactions', query: query.value } as RouteLocationRaw))
}

const isId = (value: string): boolean => /^[0-9a-z]{26}$/i.test(value)
const isUnits = (value: string): boolean => /^\d{1,15}$/.test(value)

/**
 * What the list of transactions shows: the filters in the address, and the text somebody searches for. That one can be a
 * name or worse, so it stays out of the address and the history; it is kept while they look at one of the results.
 *
 * `filter` is what GET /transactions takes. Whatever in the address is no value of its filter counts as not there.
 */
export function useTransactionFilters() {
  const route = useRoute()
  const { capabilities } = useCapabilities()
  const { filters, reset } = useQueryFilters(transactionFilters)
  const accounts = useAccounts()
  const search = useSearch()
  const listQuery = useListQuery()
  const wanted = ref(search.value.trim())

  watch(
    () => route.query,
    (query) => {
      if (barePath(route.path) !== '/app/transactions') return
      listQuery.value = Object.fromEntries(transactionFilters.flatMap((key) => (typeof query[key] === 'string' && query[key] ? [[key, query[key]]] : [])))
    },
    { immediate: true },
  )
  onBeforeRouteLeave((to) => {
    if (/^\/app\/transactions(\/|$)/.test(barePath(to.path))) return
    search.value = ''
    listQuery.value = {}
  })

  // The list waits for a pause in the typing.
  let timer: number | undefined
  watch(search, (text) => {
    window.clearTimeout(timer)
    timer = window.setTimeout(() => (wanted.value = text.trim()), 300)
  })
  onScopeDispose(() => window.clearTimeout(timer))

  const type = computed(() => oneOf(filters.type, transactionTypes))
  const status = computed(() => oneOf(filters.status, transactionStatuses))
  const id = (key: TransactionFilter): string | undefined => (isId(filters[key]) ? filters[key] : undefined)
  const day = (key: 'from' | 'to'): string | undefined => (isEntryDay(filters[key]) ? filters[key] : undefined)
  const currency = computed(() => (/^[A-Z]{3}$/.test(filters.currency) ? filters.currency : undefined))
  /** What the amounts of the filter are in: said by itself, or by the account. */
  const amountCurrency = computed(() => currency.value ?? accounts.find(filters.account)?.currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')
  const amount = computed(() => {
    const [from, to] = [filters.min, filters.max].map((value) => (isUnits(value) ? value : undefined))
    // An amount says nothing without its currency.
    return from || to || currency.value ? { currency: amountCurrency.value, from, to } : undefined
  })
  const uncategorised = computed(() => filters.uncategorised === 'true')

  const filter = computed<Record<string, QueryValue>>(() => ({
    account_id: id('account'),
    type: type.value,
    status: status.value,
    category_id: uncategorised.value ? undefined : id('category'),
    uncategorised: uncategorised.value ? 'true' : undefined,
    tag_id: id('tag'),
    contact_id: id('contact'),
    project_id: id('project'),
    cost_center_id: id('cost_center'),
    branch_id: id('branch'),
    department_id: id('department'),
    occurred_on: { from: day('from'), to: day('to') },
    amount: amount.value,
    search: wanted.value,
  }))

  /** Filters behind the button: how many are set. */
  const moreCount = computed(() => [id('account'), filter.value.category_id, id('tag'), id('contact'), id('project'), id('cost_center'), id('branch'), id('department'), day('from') ?? day('to'), amount.value].filter(Boolean).length)
  const isFiltered = computed(() => moreCount.value > 0 || !!type.value || !!status.value || uncategorised.value || !!wanted.value)

  /** Counts the clearings, for whoever holds text that is not taken over yet. */
  const clearings = ref(0)
  function clear(): void {
    clearings.value += 1
    search.value = ''
    window.clearTimeout(timer)
    wanted.value = ''
    reset()
  }

  return { filters, search, filter, amountCurrency, type, status, uncategorised, moreCount, isFiltered, clearings, clear }
}

export type TransactionFilters = ReturnType<typeof useTransactionFilters>
