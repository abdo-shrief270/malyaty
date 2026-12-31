import type { Attachment } from '#layers/attachments/app/types/attachments'
import type { Money } from '~/types/api'

// Shapes of /packages/contracts/openapi/contacts.yaml.

export type ContactRole = 'client' | 'vendor' | 'employee' | 'person'

/** What records carry of their contact, and what <ContactPicker> holds. */
export interface ContactSummary {
  id: string
  name: string
}

/** What is still open, one amount for each currency. */
export interface ContactOpenBalance {
  /** They owe the workspace. */
  receivable: Money[]
  /** The workspace owes them. */
  payable: Money[]
}

export interface Contact {
  id: string
  name: string
  phone: string | null
  email: string | null
  notes: string | null
  is_client: boolean
  is_vendor: boolean
  is_employee: boolean
  is_person: boolean
  linked_user_id: string | null
  is_archived: boolean
  /** Null without `dues.view`. */
  balance: ContactOpenBalance | null
  can: { update: boolean; delete: boolean }
  created_at: string
}

/** The body of POST and, in part, of PATCH /contacts. */
export interface ContactInput {
  name: string
  phone: string | null
  email: string | null
  notes: string | null
  is_client: boolean
  is_vendor: boolean
  is_employee: boolean
  is_person: boolean
  linked_user_id: string | null
}

/** How a total in the base currency came about. */
export interface Conversion {
  /** Amounts of other currencies are in it, at today's rates. */
  is_converted: boolean
  /** Currencies without a rate: not in the total. */
  unconverted_currencies: string[]
}

export interface ContactBalance extends ContactOpenBalance {
  contact_id: string
  in_base: Conversion & { receivable: Money; payable: Money; net: Money }
}

export type DueDirection = 'receivable' | 'payable'
export type DueKind = 'loan' | 'shared_expense' | 'milestone' | 'invoice' | 'vendor_bill' | 'expense_claim' | 'other'
export type DueStatus = 'open' | 'partial' | 'settled' | 'cancelled'

export type DuePaymentStatus = 'draft' | 'pending' | 'posted' | 'void'

/** A payment of a due: the transaction behind it, of which everybody who sees the due knows the amount and the day. */
export interface DuePayment {
  id: string
  /** What it pays, in the currency of the due. */
  amount: Money
  occurred_on: string
  /** Of the transaction. Only `posted` counts; `draft` and `pending` wait. */
  status: DuePaymentStatus
  /** The caller does not see the transaction: a private account of somebody else, or their role. */
  is_hidden: boolean
  transaction_id: string | null
  created_by: { id: string; name: string } | null
  created_at: string
  can: { remove: boolean }
}

export interface Due {
  id: string
  contact: ContactSummary
  direction: DueDirection
  kind: DueKind
  title: string
  amount: Money
  settled: Money
  remaining: Money
  /** Of what remains, what is recorded and not posted yet. */
  waiting: Money
  due_on: string | null
  status: DueStatus
  is_overdue: boolean
  /** The record of another module that made it. */
  origin: { type: string; id: string } | null
  project_id: string | null
  notes: string | null
  attachments: Attachment[]
  /** Only in the answers with one due, the first one first. */
  payments?: DuePayment[]
  can: { update: boolean; cancel: boolean; delete: boolean; settle: boolean }
  created_at: string
}

/** The body of POST and, in part, of PATCH /dues. */
export interface DueInput {
  contact_id: string
  direction: DueDirection
  title: string
  amount: Money
  due_on: string | null
  notes: string | null
}

/** The body of POST /dues/{id}/settle: a payment that is recorded now. */
export interface DuePaymentToRecord {
  account_id: string
  amount: Money
  /** What moved in the account, when that is in another currency. */
  paid?: Money
  occurred_on: string
  category_id?: string
  description?: string
  fx_typed?: { rate: string; per: string }
  status: 'pending' | 'posted'
}

/** The same with a transaction that is recorded already. */
export interface DuePaymentToLink {
  transaction_id: string
  amount?: Money
}

export interface DueSettled {
  data: Due
  meta: { payment_id: string }
}

export interface DueTotal {
  amount: Money
  remaining: Money
}

export interface DueTotals extends Conversion {
  receivable: DueTotal
  payable: DueTotal
}

/** The data of the dashboard widgets `dues_receivable` and `dues_payable` (packages/contracts/openapi/dashboard.yaml). */
export interface OpenDues extends Conversion {
  remaining: Money
  late: Money
  late_count: number
}

export interface DuePage {
  data: Due[]
  meta: { next_cursor: string | null; totals: DueTotals }
}
