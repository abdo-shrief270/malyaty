import type { Invoice, InvoiceStatus } from '../types/invoicing'

type StatusKind = 'neutral' | 'primary' | 'positive' | 'attention'

/** How far an invoice is, in a few words, the same in the list, on the home page and on its own page. */
export function useInvoiceText() {
  const { t } = useI18n()
  const { today } = useExchangeRates()
  const { counted, day, money } = useWorkText()

  const nameOf = ({ number }: Pick<Invoice, 'number'>): string => (number ? isolate(number) : t('invoices.draft'))

  function statusOf(invoice: Invoice): { text: string; kind: StatusKind } {
    const plain = (key: InvoiceStatus | 'issued', kind: StatusKind = 'neutral') => ({ text: t(`invoices.status.${key}`), kind })
    if (invoice.status === 'draft' || invoice.status === 'void') return plain(invoice.status)
    if (invoice.status === 'paid') return plain('paid', 'positive')
    if (invoice.is_overdue && invoice.due_on) return { text: lateOf(invoice.due_on), kind: 'attention' }
    if (invoice.status === 'partial') return { text: t('invoices.status.left', { amount: money(invoice.remaining) }), kind: 'primary' }
    return plain(invoice.last_sent_at ? 'sent' : 'issued', 'primary')
  }

  const lateOf = (dueOn: string): string => counted('invoices.days_late', Math.max(1, daysBetween(dueOn, today.value)))

  /** `INV-0012 · due 14 Jan 2027`. */
  function captionOf(invoice: Invoice): string {
    const about = [nameOf(invoice)]
    if (invoice.status === 'sent' || invoice.status === 'partial') about.push(...(invoice.due_on ? [dueOf(invoice)] : []))
    else if (invoice.status !== 'draft' && invoice.issued_on) about.push(day(invoice.issued_on))
    return about.join(' · ')
  }
  const dueOf = (invoice: Invoice): string => t(invoice.is_overdue ? 'work.was_due_on' : 'work.due_on', { date: day(invoice.due_on!) })

  return { nameOf, statusOf, captionOf, dueOf, lateOf }
}
