import type { Money } from '~/types/api'
import type { CategoryKind } from '#layers/categories/app/types/categories'

// Shapes of /packages/contracts/openapi/reports.yaml. Keep them in step with the contract (tests/contract.test.ts).

export type ReportView = 'by-category' | 'trend' | 'cash-flow'
export type ReportInterval = 'month' | 'week'

/** Two plain days, both included. */
export interface Days {
  from: string
  to: string
}

export interface ReportCategory {
  id: string
  name: string
  icon: string | null
  color: string | null
  is_archived: boolean
}

/** `share` is in hundredths of a percent of the total of the report: 3425 is 34.25%. */
export interface ReportCategoryChild {
  category: ReportCategory
  amount: Money
  share: number
}

export interface ReportCategoryEntry {
  /** Null for what has no category. */
  category: ReportCategory | null
  /** `own_amount` and the children together. */
  amount: Money
  share: number
  own_amount: Money
  children: ReportCategoryChild[]
}

export interface ByCategoryReport {
  period: Days
  type: CategoryKind
  total: Money
  previous: Days & { total: Money }
  categories: ReportCategoryEntry[]
}

export interface IncomeAndExpense {
  income: Money
  expense: Money
  net: Money
}

export interface ReportBucket extends Days {
  /** The period starts or ends inside this month or week. */
  is_partial: boolean
}

export interface TrendReport {
  period: Days
  interval: ReportInterval
  totals: IncomeAndExpense
  buckets: (ReportBucket & IncomeAndExpense)[]
}

export interface CashFlow {
  start_balance: Money
  opening_balances: Money
  income: Money
  expense: Money
  /** Borrowed or paid back to you: not in `income`. */
  loans_in: Money
  /** Lent, paid back or paid for others: not in `expense`. */
  loans_out: Money
  moved_in: Money
  moved_out: Money
  rate_difference: Money
  end_balance: Money
}

export interface CashFlowReport {
  period: Days
  interval: ReportInterval
  /** One of the accounts is in another currency than the base currency. */
  is_converted: boolean
  /** Currencies of which something is not in the numbers. */
  missing_currencies: string[]
  totals: CashFlow
  buckets: (ReportBucket & CashFlow)[]
}

/** The widget `month_summary`: this month until today, beside the month before until the same day. */
export interface MonthSummary extends IncomeAndExpense {
  period: Days
  previous: IncomeAndExpense & { period: Days }
}

/** The widget `top_categories`: what was spent this month until today, by the five biggest. */
export interface TopCategories {
  period: Days
  total: Money
  categories: { category: ReportCategory | null; amount: Money; share: number }[]
  rest: { count: number; amount: Money; share: number } | null
}

/** GET /dashboard (packages/contracts/openapi/dashboard.yaml). `data` is null for a widget that has none. */
export interface DashboardAnswer {
  widgets: { key: string; data: unknown }[]
}
