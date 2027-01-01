import type { Money } from '~/types/api'
import type { Conversion, ContactSummary, Due, DueKind, DueTotals } from '#layers/contacts/app/types/contacts'

// Shapes of /packages/contracts/openapi/people_ledger.yaml.

export type LoanDirection = 'lent' | 'borrowed'

/** Whose money moved: null for an old loan that touched no account. */
export interface LoanTransaction {
  /** In an account the caller does not see. Everything below is null then. */
  is_hidden: boolean
  transaction_id: string | null
  account: { id: string; name: string; type: string } | null
  amount: Money | null
  occurred_on: string | null
  status: 'posted' | 'void' | null
}

/** A loan and the due it is: they have one id. */
export interface Loan {
  id: string
  direction: LoanDirection
  due: Due
  transaction: LoanTransaction | null
  can: { cancel: boolean }
}

/** The body of POST /loans. Without an account it takes nothing of a transaction. */
export interface LoanInput {
  direction: LoanDirection
  contact_id: string
  amount: Money
  due_on?: string
  notes?: string
  account_id?: string
  occurred_on?: string
  fx_typed?: { rate: string; per: string }
}

export interface OpenDue {
  id: string
  kind: DueKind
  title: string
  amount: Money
  settled: Money
  remaining: Money
  due_on: string | null
  is_overdue: boolean
}

/** What is open with one person in one direction. */
export interface BalanceSide extends Conversion {
  /** Every currency together, at today's rates. */
  remaining_in_base: Money
  /** Each currency by itself. */
  amounts: { amount: Money; settled: Money; remaining: Money }[]
  /** The first day of those that have one. */
  due_on: string | null
  is_overdue: boolean
  count: number
  /** The first five. */
  dues: OpenDue[]
}

export interface PersonBalance {
  contact: ContactSummary
  receivable: BalanceSide | null
  payable: BalanceSide | null
}

/** GET /people-balances, and the data of the widget `people_balances`. */
export interface PeoplePage {
  data: PersonBalance[]
  meta: { next_cursor: string | null; totals: DueTotals }
}
