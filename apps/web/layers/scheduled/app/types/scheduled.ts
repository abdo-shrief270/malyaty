import type { Money } from '~/types/api'

// The shapes of /packages/contracts/openapi/scheduled.yaml.

export type SimpleKind = 'salary' | 'recurring_income' | 'recurring_expense' | 'subscription' | 'variable_bill'
/** What is paid in parts, and has an end. */
export type PlanKind = 'loan' | 'installment' | 'card_installment' | 'gameya'
export type ScheduledKind = SimpleKind | PlanKind
export type ScheduledDirection = 'inflow' | 'outflow'
export type ScheduledFrequency = 'weekly' | 'monthly' | 'quarterly' | 'yearly' | 'custom'
export type ScheduledPostingMode = 'auto' | 'confirm'
export type ScheduledItemStatus = 'active' | 'paused' | 'completed'

export interface ScheduleInput {
  frequency: ScheduledFrequency
  interval: number
  starts_on: string
  ends_on: string | null
  total_occurrences: number | null
}

export type LoanMethod = 'flat' | 'reducing'
export interface LoanInput {
  principal: Money
  /** Percent a year, as a decimal string. */
  annual_rate: string
  method: LoanMethod
}

/** What is paid in parts and how far it is. */
export interface SchedulePlan {
  /** How many payments there are, those of `paid_before` included. */
  count: number
  paid: number
  paid_before: number
  /** All of it without interest and fee. */
  total: Money
  left: Money
  /** What all of it costs today: `left` with interest and fees that are due. Null for a gam'eya, which cannot be settled early. */
  to_settle: Money | null
  /** A payment was recorded, waits or was skipped: the terms stay as they are. */
  is_fixed: boolean
  loan: LoanInput | null
  fee: Money | null
  /** `turn_on` is null when it had come before the app was used. */
  gameya: { turn: number; turn_on: string | null; payout: Money } | null
}

export interface PlannedPayment {
  number: number
  due_on: string
  direction: ScheduledDirection
  amount: Money
  principal: Money | null
  interest: Money | null
}

/** Every payment of something paid in parts, before it is saved. */
export interface SchedulePlanPreview {
  amount: Money
  /** What is still to be paid, with interest and fee. */
  total: Money
  total_interest: Money
  payout: Money | null
  /** At most 60. */
  payments: PlannedPayment[]
}

/** The terms of what is paid in parts. */
export interface PlanTerms {
  amount?: Money
  direction?: ScheduledDirection
  loan?: LoanInput
  paid_before?: number
  turn?: number
  fee?: Money | null
}

/** What a preview asks for. A purchase is in place of `amount`. */
export type PreviewInput = ScheduleInput & { kind?: PlanKind; purchase_id?: string } & PlanTerms

export interface ScheduledAccount {
  id: string
  name: string
  type: string
}

export interface ScheduledItem {
  id: string
  kind: ScheduledKind
  direction: ScheduledDirection
  title: string
  amount: Money
  /** Somebody enters what it really was each time. */
  amount_is_estimate: boolean
  /** Null for what simply repeats. */
  plan: SchedulePlan | null
  account: ScheduledAccount
  category: { id: string; name: string; icon: string | null; color: string | null } | null
  contact: { id: string; name: string } | null
  schedule: ScheduleInput & {
    last_on: string | null
    /** Where another rhythm begins unless somebody chooses another day. Null when nothing is left. */
    continues_on: string | null
  }
  /** The first open day, which can have passed. */
  next_on: string | null
  posting_mode: ScheduledPostingMode
  status: ScheduledItemStatus
  visibility: 'workspace' | 'private'
  can: { update: boolean; pause: boolean; resume: boolean; settle_early: boolean; delete: boolean }
  created_at: string
}

export interface ScheduledItemInput extends PlanTerms {
  kind: ScheduledKind
  title: string
  account_id: string
  /** Not for what has categories of its own (a loan, a gam'eya). */
  category_id?: string | null
  /** In place of `amount`: what is on the card already, and is paid in instalments from now on. */
  purchase_id?: string
  contact_id: string | null
  posting_mode: ScheduledPostingMode
  schedule: ScheduleInput
}

export type OccurrenceStatus = 'upcoming' | 'due' | 'overdue' | 'posted' | 'skipped'
export type OccurrenceProblem = 'rate_missing' | 'account_archived' | 'category_archived' | 'contact_archived' | 'member_left' | 'other'

export interface ScheduledOccurrence {
  id: string
  item: Pick<ScheduledItem, 'id' | 'kind' | 'direction' | 'title' | 'posting_mode' | 'amount_is_estimate' | 'account'>
  due_on: string
  /** Go by this one and not by that of the item: a gam'eya goes out, and its turn comes in. */
  direction: ScheduledDirection
  /** What was planned. What really moved is in `transaction`. */
  amount: Money
  /** What it takes off a plan, and the interest or the fee that comes with it: `amount` is both together. */
  principal: Money | null
  interest: Money | null
  status: OccurrenceStatus
  /** Skipped, because all that was left was paid at once. */
  settled_early: boolean
  /** Why the app could not record it by itself. */
  problem: OccurrenceProblem | null
  transaction: { id: string; status: 'pending' | 'posted'; account_id: string; amount: Money; occurred_on: string } | null
  transaction_is_hidden: boolean
  can: { confirm: boolean; skip: boolean; reopen: boolean }
}

/** What was different from the plan. */
export interface ConfirmInput {
  amount?: Money
  occurred_on?: string
  account_id?: string
}

/** What was paid when somebody pays all that is left. */
export type SettleInput = ConfirmInput

export interface SchedulePreview {
  days: string[]
  /** How many there are in all. Null when it goes on. */
  count: number | null
  last_on: string | null
  plan: SchedulePlanPreview | null
}

/** The data of the widget `upcoming`. */
export interface UpcomingData {
  occurrences: ScheduledOccurrence[]
  count: number
}
