import type { QueryValue } from '~/utils/api-client'
import type { Transaction, TransactionPage, TransactionTotals } from '../types/transactions'

/** Transactions, page by page, with their totals. It starts over when the filter changes. Without `transactions.view` it asks nothing. */
export function useTransactionList(filter: () => Record<string, QueryValue>, options: { limit?: number } = {}) {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  /** Of everything that matches, as the API adds it up; null until that is known. */
  const totals = shallowRef<TransactionTotals | null>(null)
  /** A reload behind the rows that are shown. */
  const isQuiet = ref(false)
  let calls = 0

  async function page(cursor: string | null) {
    if (!can('transactions.view')) return { data: [], meta: { next_cursor: null } }
    const call = cursor ? calls : ++calls
    if (!cursor && !isQuiet.value) totals.value = null
    const answer = await api.get<TransactionPage>('/transactions', { query: { cursor, limit: options.limit ?? 25, filter: filter() } })
    if (call === calls) totals.value = answer.meta.totals
    return answer
  }

  const text = computed(() => JSON.stringify(filter()))
  watch(text, () => (isQuiet.value = false))
  const list = useCursorList<Transaction>(page, { watch: [text] })

  /** Asks again after a change, with what is on screen left there until the answer comes. */
  async function reloadQuietly(): Promise<void> {
    isQuiet.value = true
    await list.reload()
    isQuiet.value = false
  }

  return { ...list, pending: computed(() => list.pending.value && !isQuiet.value), totals, reloadQuietly }
}
