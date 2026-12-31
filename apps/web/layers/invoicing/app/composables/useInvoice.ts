import type { ApiData } from '~/types/api'
import type { InvoiceWithItems } from '../types/invoicing'

/** One invoice with its lines and payments, for who may see invoices. */
export function useInvoice(id: string) {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  return useRecord<InvoiceWithItems | null>(async () => (can('invoicing.view') ? (await api.get<ApiData<InvoiceWithItems>>(`/invoices/${id}`)).data : null))
}
