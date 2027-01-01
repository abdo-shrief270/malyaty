import type { Money, Workspace } from '~/types/api'

// The shapes of /packages/contracts/openapi/budgets.yaml. Keep them in step with the contract (tests/contract.test.ts).

export type BudgetMode = Workspace['budget_mode']
export type BudgetGroupKey = 'needs' | 'wants' | 'savings'
/** Whole percents of the income that add up to 100. */
export type BudgetTargets = Record<BudgetGroupKey, number>

export interface BudgetCategory {
  id: string
  name: string
  icon: string | null
  color: string | null
  is_archived: boolean
  parent_id: string | null
}

export interface Budget {
  id: string
  scope_type: 'category' | 'project' | 'cost_center'
  scope_id: string
  /** Null for a project or a cost center: their names come from their own endpoints. */
  category: BudgetCategory | null
  period: 'monthly' | 'total'
  amount: Money
  rollover: boolean
  alert_thresholds: number[]
  starts_on: string
  ends_on: string | null
  can: { update: boolean; delete: boolean }
}

/** What there is to spend and what is spent of it. */
export interface BudgetUsage {
  amount: Money
  /** Below zero when too much was spent the month before. */
  carried_over: Money
  spent: Money
  /** `amount` + `carried_over` - `spent`: below zero when more was spent. */
  left: Money
  /** Can be above 100. Null when there is nothing to spend. */
  percent: number | null
}

export interface BudgetMonthOf extends BudgetUsage {
  /** Its own `amount` is the present one; that of the month is beside it. */
  budget: Budget
  thresholds_passed: number[]
}

export interface BudgetSpentCategory {
  category: BudgetCategory | null
  spent: Money
}

export interface BudgetGroupMonth extends BudgetUsage {
  group: BudgetGroupKey
  target_percent: number
  spending: Money
  /** What was put aside for goals. Only `savings` has it. */
  /** Null for a member who may not see the goals; then it is in no other number either. */
  set_aside: Money | null
  thresholds_passed: number[]
  categories: BudgetSpentCategory[]
}

export interface BudgetPercentage {
  has_income: boolean
  groups: BudgetGroupMonth[]
  without_group: { spent: Money; categories: BudgetSpentCategory[] }
  unconverted_currencies: string[]
}

export interface BudgetStatus {
  month: string
  /** The mode of that month. */
  mode: BudgetMode
  income: Money
  expense: Money
  /** Null for a month that is not the current one. */
  days_left: number | null
  total: BudgetUsage | null
  per_day: Money | null
  budgets: BudgetMonthOf[]
  percentage: BudgetPercentage | null
}

export interface Envelope extends BudgetUsage {
  category: BudgetCategory
  rollover: boolean
  thresholds_passed: number[]
}

export interface EnvelopeMonth {
  month: string
  /** The first month of this time in the mode. */
  since: string
  income: Money
  from_before: Money
  allotted: Money
  /** `income` + `from_before` - `allotted`. */
  to_allot: Money
  envelopes: Envelope[]
  without_envelope: { spent: Money; left: Money; categories: BudgetSpentCategory[] }
}

export interface BudgetInput {
  scope_type: Budget['scope_type']
  scope_id: string
  period: Budget['period']
  amount: Money
  rollover: boolean
  alert_thresholds: number[]
  starts_on?: string
  ends_on?: string
}

export interface CategoryLimitInput {
  category_id: string
  amount: Money
  rollover?: boolean
  alert_thresholds?: number[]
}

export interface EnvelopeInput {
  category_id: string
  /** Null takes back what was said for this month. */
  amount: Money | null
  rollover?: boolean
}

/** The widget `budgets`, for the current month. */
export interface BudgetsWidgetData {
  month: string
  mode: BudgetMode
  days_left: number
  total: BudgetUsage | null
  per_day: Money | null
  /** At most five, the ones closest to their end or beyond it first. */
  rows: (BudgetUsage & { type: Budget['scope_type'] | 'budget_group'; id: string; category: BudgetCategory | null; thresholds_passed: number[] })[]
}
