import type { RouteLocationRaw } from 'vue-router'
import type { Days } from '../types/reports'

export interface EntriesFilter {
  type: 'income' | 'expense'
  days: Days
  account?: string
  contact?: string
  tag?: string
  /** The id of one, or null for what has none. */
  category?: string | null
}

/**
 * The address of the transactions a number of a report is made of: the same days and filters, and only what is recorded.
 * Undefined for who may not see transactions.
 */
export function useReportLinks() {
  const localePath = useLocalePath()
  const { can } = useCapabilities()

  function entries({ type, days, category, ...narrowed }: EntriesFilter): string | undefined {
    if (!can('transactions.view')) return undefined
    const query = { ...narrowed, type, status: 'posted', ...(category === null ? { uncategorised: 'true' } : { category }), from: days.from, to: days.to }
    return localePath({ path: '/app/transactions', query } as RouteLocationRaw)
  }

  return { entries }
}
