import type { Money } from '~/types/api'
import type { Attachment } from '#layers/attachments/app/types/attachments'
import type { Conversion, DuePayment, DuePaymentToRecord } from '#layers/contacts/app/types/contacts'

// The shapes of /packages/contracts/openapi/invoicing.yaml.

export type InvoiceStatus = 'draft' | 'sent' | 'partial' | 'paid' | 'void'
export type InvoiceLanguage = 'ar' | 'en'

interface Named {
  id: string
  name: string
}

export interface InvoiceItem {
  description: string
  /** `1` or `2.50`. */
  quantity: string
  unit_amount: Money
  amount: Money
  milestone_id: string | null
  time_entry_ids: string[]
}

export interface Invoice {
  id: string
  number: string | null
  status: InvoiceStatus
  is_overdue: boolean
  contact: Named
  project: Named | null
  currency: string
  subtotal: Money
  discount: Money
  total: Money
  paid: Money
  waiting: Money
  remaining: Money
  issued_on: string | null
  due_on: string | null
  language: InvoiceLanguage
  last_sent_at: string | null
  can: { update: boolean; delete: boolean; issue: boolean; send: boolean; pay: boolean; void: boolean }
  created_at: string
}

export interface InvoiceSender {
  name: string
  tagline: string | null
  address: string | null
  payment_details: string | null
}

export interface InvoiceClient {
  name: string
  email: string | null
  phone: string | null
}

/** The answers with one invoice. */
export interface InvoiceWithItems extends Invoice {
  notes: string | null
  items: InvoiceItem[]
  from: InvoiceSender
  to: InvoiceClient
  payments: DuePayment[]
  due_id: string | null
  issued_at: string | null
  last_sent_to: string | null
  sent_count: number
  created_by: Named | null
}

export interface InvoiceItemInput {
  description: string
  quantity?: string
  unit_amount: Money
  milestone_id?: string
  time_entry_ids?: string[]
}

export interface InvoiceInput {
  project_id: string | null
  /** With a project they are the project's, and left out. */
  contact_id?: string
  currency?: string
  issued_on: string | null
  due_on: string | null
  language: InvoiceLanguage
  notes: string | null
  discount: Money | null
  items: InvoiceItemInput[]
}

export interface InvoiceTotals extends Conversion {
  billed: Money
  paid: Money
  open: Money
  overdue: Money
  paid_this_month: Money
}

export interface InvoicePage {
  data: Invoice[]
  meta: { next_cursor: string | null; totals: InvoiceTotals }
}

/** The widget `invoices_unpaid`. */
export interface UnpaidInvoicesData {
  data: Invoice[]
  meta: { totals: InvoiceTotals }
}

export interface InvoicePaid {
  data: InvoiceWithItems
  meta: { payment_id: string }
}
export type { DuePaymentToRecord }

export interface InvoiceSettingsInput {
  business_name: string | null
  tagline: string | null
  address: string | null
  payment_details: string | null
  default_notes: string | null
  default_language: InvoiceLanguage
  due_days: number
  prefix: string
  next_number: number
  digits: number
}

export interface InvoiceSettings extends InvoiceSettingsInput {
  next_number_text: string
  logo: Attachment | null
  can: { update: boolean }
}

/** What is printed, of an invoice that is there or of one that is being typed. */
export interface SheetData {
  number: string | null
  status: InvoiceStatus
  language: InvoiceLanguage
  currency: string
  issued_on: string | null
  due_on: string | null
  from: InvoiceSender
  to: InvoiceClient | null
  items: { description: string; quantity: string; unit: number | null; amount: number | null }[]
  subtotal: number
  discount: number
  total: number
  paid: number
  notes: string | null
}
