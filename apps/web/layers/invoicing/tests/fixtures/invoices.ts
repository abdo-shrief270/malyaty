import type { Invoice, InvoiceItem, InvoiceSettings, InvoiceWithItems } from '#layers/invoicing/app/types/invoicing'
import * as shell from '../../../../tests/fixtures/data'
import { attachment, ids as fileIds } from '../../../attachments/tests/fixtures/attachments'
import { ids as contactIds, payment } from '../../../contacts/tests/fixtures/contacts'
import { egp, ids as projectIds } from '../../../projects/tests/fixtures/projects'
import { ids as timeIds, website } from '../../../time_tracking/tests/fixtures/time'

// Sample answers of /packages/contracts/openapi/invoicing.yaml, checked against it by tests/contract.test.ts.
// Today is 22 December 2026.

const id = (n: number): string => `01jinv${String(n).padStart(20, '0')}`
export const ids = { eight: id(8), nine: id(9), ten: id(10), eleven: id(11), twelve: projectIds.invoice, draft: id(13), due: id(50), firstPart: id(60), whole: id(61) }
export const invoiceKeys = ['invoicing.view', 'invoicing.create', 'invoicing.update', 'invoicing.delete', 'invoicing.manage']

const delta = { id: contactIds.delta, name: 'Delta Marketing' }
const mona = { id: contactIds.mona, name: 'منى عادل' }
export const from = { name: 'Omar Hassan', tagline: 'Web design and development', address: null, payment_details: 'Bank transfer: Nile Bank\n1234 5678 9012' }

const never = { update: false, delete: false, issue: false, send: false, pay: false, void: false }
export const canOf = {
  draft: { ...never, update: true, delete: true, issue: true, send: true },
  sent: { ...never, send: true, pay: true, void: true },
  partial: { ...never, send: true, pay: true },
  paid: { ...never, send: true },
  void: never,
}

export const item = (description: string, quantity: string, unit: number, amount: number, changes: Partial<InvoiceItem> = {}): InvoiceItem => ({
  description,
  quantity,
  unit_amount: egp(unit),
  amount: egp(amount),
  milestone_id: null,
  time_entry_ids: [],
  ...changes,
})

export function invoice(own: string, items: InvoiceItem[], changes: Partial<InvoiceWithItems> = {}): InvoiceWithItems {
  const subtotal = items.reduce((sum, { amount }) => sum + amount.amount, 0)
  const total = subtotal - (changes.discount?.amount ?? 0)
  const status = changes.status ?? 'sent'
  const isOpen = ['sent', 'partial'].includes(status)
  const paid = changes.paid?.amount ?? (status === 'paid' ? total : 0)
  const contact = changes.contact ?? delta
  return {
    id: own,
    number: null,
    status,
    is_overdue: false,
    contact,
    project: null,
    currency: 'EGP',
    subtotal: egp(subtotal),
    discount: egp(0),
    total: egp(total),
    paid: egp(paid),
    waiting: egp(0),
    remaining: egp(isOpen ? total - paid : 0),
    issued_on: status === 'draft' ? null : '2026-12-22',
    due_on: status === 'draft' ? null : '2027-01-05',
    language: 'en',
    last_sent_at: status === 'draft' ? null : '2026-12-22T08:10:00Z',
    can: canOf[status],
    created_at: '2026-12-22T08:04:00Z',
    notes: 'Thank you for working with me.',
    items,
    from,
    to: { name: contact.name, email: contact.id === delta.id ? 'accounts@delta.example' : null, phone: null },
    payments: [],
    due_id: status === 'draft' ? null : ids.due,
    issued_at: status === 'draft' ? null : '2026-12-22T08:10:00Z',
    last_sent_to: status === 'draft' ? null : 'accounts@delta.example',
    sent_count: status === 'draft' ? 0 : 1,
    created_by: { id: shell.ids.user, name: 'Omar Adel' },
    ...changes,
  }
}

/** Newest first, as the API sorts them. */
export const invoices: InvoiceWithItems[] = [
  invoice(ids.draft, [item('A small shop', '1', 480_000, 480_000)], { status: 'draft', contact: mona }),
  invoice(
    ids.twelve,
    [
      item('Website design, second payment', '1', 1_500_000, 1_500_000, { milestone_id: projectIds.second }),
      item('Extra programming\nHours in December', '12.50', 40_000, 500_000, { time_entry_ids: [timeIds.survey] }),
    ],
    { number: 'INV-0012', project: website, due_on: '2027-01-14' },
  ),
  invoice(ids.eleven, [item('Brand identity', '1', 1_200_000, 1_200_000)], { number: 'INV-0011', issued_on: '2026-11-27', due_on: '2026-12-11', is_overdue: true }),
  invoice(ids.ten, [item('Menu app', '45', 40_000, 1_800_000)], {
    number: 'INV-0010',
    status: 'partial',
    contact: mona,
    paid: egp(800_000),
    payments: [payment(ids.firstPart, egp(800_000), { occurred_on: '2026-12-15' })],
  }),
  invoice(ids.nine, [item('Design', '1', 1_500_000, 1_500_000)], { number: 'INV-0009', status: 'paid', issued_on: '2026-12-10', due_on: '2026-12-24', payments: [payment(ids.whole, egp(1_500_000), { occurred_on: '2026-12-12' })] }),
  invoice(ids.eight, [item('A mistake', '1', 100_000, 100_000)], { number: 'INV-0008', status: 'void', issued_on: '2026-11-28' }),
]

export const settings: InvoiceSettings = {
  business_name: 'Omar Hassan',
  tagline: from.tagline,
  address: null,
  payment_details: from.payment_details,
  default_notes: 'Thank you for working with me.',
  default_language: 'en',
  due_days: 14,
  prefix: 'INV-',
  next_number: 13,
  digits: 4,
  next_number_text: 'INV-0013',
  logo: null,
  can: { update: true },
}
export const logo = attachment(fileIds.photo, 'logo.png', { attachable_type: 'invoice_settings' as never, kind: 'other', mime: 'image/png' })

/** As the lists give it. */
export function summaryOf(full: InvoiceWithItems): Invoice {
  const { notes: _n, items: _i, from: _f, to: _t, payments: _p, due_id: _d, issued_at: _a, last_sent_to: _l, sent_count: _s, created_by: _c, ...summary } = full
  return summary
}
