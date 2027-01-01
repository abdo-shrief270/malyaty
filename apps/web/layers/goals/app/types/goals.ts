import type { Money } from '~/types/api'

// The shapes of /packages/contracts/openapi/goals.yaml. Keep them in step with the contract (tests/contract.test.ts).

export type GoalStatus = 'active' | 'reached' | 'archived'

export interface Goal {
  id: string
  name: string
  status: GoalStatus
  target: Money
  /** What was put in and counts. Can be more than the target. */
  saved: Money
  missing: Money
  /** Can be above 100. */
  percent: number
  target_on: string | null
  /** Zero when the day is in this month or has passed. Null without a day. */
  months_left: number | null
  /** What to put aside each month, this one with them. All that is missing when the day has passed. Null without a day. */
  suggested_monthly: Money | null
  /** Null when none was chosen, and when it is hidden from the caller. */
  account: { id: string; name: string } | null
  can: { update: boolean; delete: boolean; contribute: boolean }
  created_at: string
}

export interface GoalInput {
  name: string
  target: Money
  target_on: string | null
  account_id: string | null
}

export interface GoalContribution {
  id: string
  amount: Money
  contributed_on: string
  note: string | null
  /** Null when it names none, and when that is hidden from the caller. */
  transaction_id: string | null
  /** False when the transaction it names was cancelled. */
  counts: boolean
  created_by: { id: string; name: string } | null
  can: { delete: boolean }
  created_at: string
}

export interface ContributionInput {
  amount: Money
  contributed_on: string
  note: string | null
  transaction_id: string | null
}

export interface ContributionSaved {
  data: GoalContribution
  meta: { goal: Goal }
}

/** The widget `goals`: at most four active ones, the nearest day first. */
export interface GoalsWidgetData {
  goals: Goal[]
  count: number
}
