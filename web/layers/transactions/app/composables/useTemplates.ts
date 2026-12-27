import type { ApiPage } from '~/types/api'
import type { TransactionTemplate } from '../types/transactions'

/** Favourites first, then in the order of the list. */
export const orderTemplates = (templates: TransactionTemplate[]): TransactionTemplate[] =>
  [...templates].sort((a, b) => Number(b.is_favorite) - Number(a.is_favorite) || a.sort - b.sort || (a.id < b.id ? -1 : 1))

/** All the templates the member may use: their own and the shared ones. Without `transactions.view` it asks nothing. */
export function useTemplates() {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()

  const record = useRecord<TransactionTemplate[]>(async () => {
    if (!can('transactions.view')) return []
    const found: TransactionTemplate[] = []
    let cursor: string | null = null
    do {
      const page: ApiPage<TransactionTemplate> = await api.get('/templates', { query: { cursor, limit: 100 } })
      found.push(...page.data)
      cursor = page.meta.next_cursor
    } while (cursor)
    return orderTemplates(found)
  })

  const put = (template: TransactionTemplate): void => record.set(orderTemplates([...(record.data.value ?? []).filter((item) => item.id !== template.id), template]))
  const drop = (id: string): void => record.set((record.data.value ?? []).filter((item) => item.id !== id))

  return { ...record, put, drop }
}
