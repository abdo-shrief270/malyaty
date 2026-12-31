import type { Money } from '~/types/api'

// The shapes of /packages/contracts/openapi/scheduled.yaml.

export type ScheduledKind = 'salary' | 'recurring_income' | 'recurring_expense' | 'subscription' | 'variable_bill'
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
  can: { update: boolean; pause: boolean; resume: boolean; delete: boolean }
  created_at: string
}

export interface ScheduledItemInput {
  kind: ScheduledKind
  title: string
  amount: Money
  account_id: string
  category_id: string | null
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
  /** What was planned. What really moved is in `transaction`. */
  amount: Money
  status: OccurrenceStatus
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

export interface SchedulePreview {
  days: string[]
  /** How many there are in all. Null when it goes on. */
  count: number | null
  last_on: string | null
}

/** The data of the widget `upcoming`. */
export interface UpcomingData {
  occurrences: ScheduledOccurrence[]
  count: number
}
