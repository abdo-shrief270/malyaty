import type { ApiData } from '~/types/api'
import type { InvoiceSender, InvoiceSettings } from '../types/invoicing'

/** What is on every invoice of the workspace, for who may see invoices. */
export function useInvoiceSettings() {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  return useRecord<InvoiceSettings | null>(async () => (can('invoicing.view') ? (await api.get<ApiData<InvoiceSettings>>('/invoice-settings')).data : null))
}

/** Who a new invoice is from: the name of the workspace stands in for one of its own. */
export function useInvoiceSender() {
  const { current } = useWorkspaces()
  return (settings: Pick<InvoiceSettings, 'business_name' | 'tagline' | 'address' | 'payment_details'>): InvoiceSender => ({
    name: settings.business_name?.trim() || current.value?.name || '',
    tagline: settings.tagline,
    address: settings.address,
    payment_details: settings.payment_details,
  })
}
