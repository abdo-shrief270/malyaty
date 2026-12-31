import type { Money } from '~/types/api'
import type { Invoice, InvoiceInput, InvoiceItemInput, InvoiceSettings, InvoiceWithItems, InvoiceLanguage, SheetData } from '../types/invoicing'
import { lineAmount, quantityText, readQuantity } from './invoice-amounts'
import { addDays } from '../../../projects/app/utils/work'

/** The chips over the list, and what each asks the API for. */
export const invoiceChips = { all: undefined, waiting: 'unpaid', late: 'overdue', paid: 'paid', drafts: 'draft' } as const
export type InvoiceChip = keyof typeof invoiceChips

export const MAX_INVOICE_LINES = 100
/** The most time entries on one invoice, on all its lines together. */
export const MAX_INVOICE_TIME = 1000

/** One line of an invoice as somebody fills it in. */
export interface InvoiceDraftLine {
  /** For the page only. */
  key: number
  description: string
  quantity: string
  price: number | null
  /** What is typed as the price is no amount. */
  wrong: boolean
  milestone: string | null
  time: string[]
}

export interface InvoiceDraft {
  contact: { id: string; name: string } | null
  project: { id: string; name: string } | null
  issued_on: string
  due_on: string
  language: InvoiceLanguage
  currency: string | null
  lines: InvoiceDraftLine[]
  discount: number | null
  notes: string
}

let lastKey = 0
export const newInvoiceLine = (filled: Partial<InvoiceDraftLine> = {}): InvoiceDraftLine => ({ description: '', quantity: '1', price: null, wrong: false, milestone: null, time: [], ...filled, key: ++lastKey })
export const isBlankLine = (line: InvoiceDraftLine): boolean => !line.description.trim() && line.price === null && !line.wrong && !line.milestone && !line.time.length

/** The day to pay by that comes from the settings. */
export const usualDueDay = (issuedOn: string, settings: Pick<InvoiceSettings, 'due_days'>): string => (/^\d{4}-\d{2}-\d{2}$/.test(issuedOn) ? addDays(issuedOn, settings.due_days) : '')

/** The draft of the API as a form. Days it has not fixed yet show what they would be today. */
export function invoiceDraftOf(invoice: InvoiceWithItems, settings: Pick<InvoiceSettings, 'due_days'>, today: string): InvoiceDraft {
  const issuedOn = invoice.issued_on ?? today
  return {
    contact: { ...invoice.contact },
    project: invoice.project && { ...invoice.project },
    issued_on: issuedOn,
    due_on: invoice.due_on ?? usualDueDay(issuedOn, settings),
    language: invoice.language,
    currency: invoice.currency,
    lines: invoice.items.map((item) => newInvoiceLine({ description: item.description, quantity: item.quantity, price: item.unit_amount.amount, milestone: item.milestone_id, time: [...item.time_entry_ids] })),
    discount: invoice.discount.amount || null,
    notes: invoice.notes ?? '',
  }
}

/** Everything somebody can type or choose, to tell whether they did. */
export const invoiceDraftContent = (draft: InvoiceDraft): string => JSON.stringify({ ...draft, contact: draft.contact?.id, project: draft.project?.id, lines: draft.lines.map(({ key: _key, ...line }) => line) })

/** Lines without the ends of lines that nobody sees. */
export const tidyLines = (text: string): string =>
  text
    .replace(/\r\n?/g, '\n')
    .split('\n')
    .map((line) => line.trim())
    .filter(Boolean)
    .join('\n')

function itemInput(line: InvoiceDraftLine, currency: string): InvoiceItemInput {
  return {
    description: tidyLines(line.description),
    // Of time it is what the API makes of the hours.
    ...(line.time.length ? { time_entry_ids: line.time } : { quantity: quantityText(readQuantity(line.quantity)!) }),
    unit_amount: { amount: line.price!, currency },
    ...(line.milestone ? { milestone_id: line.milestone } : {}),
  }
}

/**
 * What the API takes. The days that nobody chose are left to it: a draft that is sent next week is dated next week.
 *
 *   fixed   the days that are chosen on the saved draft
 */
export function invoiceInput(draft: InvoiceDraft, settings: Pick<InvoiceSettings, 'due_days'>, today: string, fixed: Pick<Invoice, 'issued_on' | 'due_on'> = { issued_on: null, due_on: null }): InvoiceInput {
  const currency = draft.currency!
  const isUsualDay = draft.issued_on === today && !fixed.issued_on
  const isUsualDue = draft.due_on === usualDueDay(draft.issued_on, settings) && !fixed.due_on
  return {
    project_id: draft.project?.id ?? null,
    ...(draft.project ? {} : { contact_id: draft.contact!.id, currency }),
    issued_on: isUsualDay ? null : draft.issued_on,
    due_on: isUsualDue ? null : draft.due_on,
    language: draft.language,
    notes: draft.notes.trim() || null,
    discount: draft.discount ? { amount: draft.discount, currency } : null,
    items: draft.lines.map((line) => itemInput(line, currency)),
  }
}

/** Only what differs, and all that has a price too when what it belongs to does: the currency can be another one. */
export function invoiceChanges(now: InvoiceInput, before: InvoiceInput): Partial<InvoiceInput> {
  const changes = Object.fromEntries(Object.entries(now).filter(([name, value]) => JSON.stringify(value) !== JSON.stringify(before[name as keyof InvoiceInput]))) as Partial<InvoiceInput>
  return 'project_id' in changes || 'currency' in changes ? { ...changes, discount: now.discount, items: now.items } : changes
}

/** What a line comes to; null while something of it is missing. */
export function invoiceLineAmount(line: InvoiceDraftLine): number | null {
  const quantity = readQuantity(line.quantity)
  return quantity === null || line.price === null || line.price < 0 || line.wrong ? null : lineAmount(quantity, line.price)
}

export const sheetOf = (invoice: InvoiceWithItems, number: string | null = invoice.number): SheetData => ({
  number,
  status: invoice.status,
  language: invoice.language,
  currency: invoice.currency,
  issued_on: invoice.issued_on,
  due_on: invoice.due_on,
  from: invoice.from,
  to: invoice.to,
  items: invoice.items.map((item) => ({ description: item.description, quantity: item.quantity, unit: item.unit_amount.amount, amount: item.amount.amount })),
  subtotal: invoice.subtotal.amount,
  discount: invoice.discount.amount,
  total: invoice.total.amount,
  paid: invoice.paid.amount,
  notes: invoice.notes,
})

/** `INV-0013` as the settings hold it. Null when it does not end with a number the API takes. */
export function readNextNumber(text: string): { prefix: string; next_number: number; digits: number } | null {
  const [, prefix, digits] = /^(.*?)(\d{1,9})$/.exec(text.trim()) ?? []
  if (prefix === undefined || !digits || prefix.length > 20 || Number(digits) < 1) return null
  return { prefix, next_number: Number(digits), digits: digits.length }
}

/** A draft whose stage keeps the caller from sending it: only who may change the project may ask for a stage. */
export const isHeldByStage = ({ status, can, items }: Pick<InvoiceWithItems, 'status' | 'can' | 'items'>): boolean => status === 'draft' && can.update && !can.send && items.some((item) => item.milestone_id)

/** Something of it is paid or on its way: it cannot be cancelled. */
export const hasPayments = ({ paid, waiting }: { paid: Money; waiting: Money }): boolean => paid.amount > 0 || waiting.amount > 0
