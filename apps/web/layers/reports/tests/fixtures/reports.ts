import type { ByCategoryReport, CashFlow, CashFlowReport, CustomEntry, CustomReport, Days, MonthSummary, ReportBucket, ReportCategory, ReportExport, ReportGroup, ReportInterval, TopCategories, TrendReport } from '#layers/reports/app/types/reports'
import { categories, ids as categoryIds } from '../../../categories/tests/fixtures/categories'
import { egp } from '../../../transactions/tests/fixtures/transactions'

// Sample answers of /packages/contracts/openapi/reports.yaml, checked against it by tests/contract.test.ts.

export { egp, today } from '../../../transactions/tests/fixtures/transactions'
export const december: Days = { from: '2026-12-01', to: '2026-12-31' }

const categoryOf = (id: string): ReportCategory => {
  const { name, icon, color, is_archived } = categories.find((item) => item.id === id)!
  return { id, name, icon, color, is_archived }
}

export const byCategory: ByCategoryReport = {
  period: december,
  type: 'expense',
  total: egp(1_243_000),
  previous: { from: '2026-11-01', to: '2026-11-22', total: egp(1_323_000) },
  categories: [
    {
      category: categoryOf(categoryIds.home),
      amount: egp(700_000),
      share: 5632,
      own_amount: egp(100_000),
      children: [{ category: categoryOf(categoryIds.rent), amount: egp(600_000), share: 4827 }],
    },
    {
      category: categoryOf(categoryIds.food),
      amount: egp(420_000),
      share: 3379,
      own_amount: egp(0),
      children: [
        { category: categoryOf(categoryIds.groceries), amount: egp(300_000), share: 2414 },
        { category: categoryOf(categoryIds.eatingOut), amount: egp(120_000), share: 965 },
      ],
    },
    { category: null, amount: egp(122_700), share: 987, own_amount: egp(122_700), children: [] },
    { category: categoryOf(categoryIds.oldHobby), amount: egp(300), share: 2, own_amount: egp(300), children: [] },
  ],
}
export const received: ByCategoryReport = {
  period: december,
  type: 'income',
  total: egp(1_845_000),
  previous: { from: '2026-11-01', to: '2026-11-22', total: egp(0) },
  categories: [{ category: categoryOf(categoryIds.salary), amount: egp(1_845_000), share: 10_000, own_amount: egp(1_845_000), children: [] }],
}
export const nothingSpent: ByCategoryReport = { ...byCategory, total: egp(0), previous: { ...byCategory.previous, total: egp(0) }, categories: [] }

const day = (date: Date): string => date.toISOString().slice(0, 10)

/** The months, or weeks from Saturday, of a period, as the API cuts them. */
export function bucketsOf({ from, to }: Days, interval: ReportInterval): ReportBucket[] {
  const buckets: ReportBucket[] = []
  let start = new Date(`${from}T00:00:00Z`)
  if (interval === 'month') start.setUTCDate(1)
  else start.setUTCDate(start.getUTCDate() - ((start.getUTCDay() + 1) % 7))
  while (day(start) <= to) {
    const next = new Date(start)
    if (interval === 'month') next.setUTCMonth(next.getUTCMonth() + 1)
    else next.setUTCDate(next.getUTCDate() + 7)
    const [first, last] = [day(start), day(new Date(next.getTime() - 86_400_000))]
    const bucket = { from: first < from ? from : first, to: last > to ? to : last }
    buckets.push({ ...bucket, is_partial: bucket.from !== first || bucket.to !== last })
    start = next
  }
  return buckets
}

const sum = (amounts: number[]) => egp(amounts.reduce((total, amount) => total + amount, 0))

/** `of` gives what came in and went out in each bucket. */
export function trend(period: Days, interval: ReportInterval = 'month', of: (index: number, bucket: ReportBucket) => [number, number] = (index) => [1_800_000, 1_100_000 + ((index * 370_000) % 1_000_000)]): TrendReport {
  const buckets = bucketsOf(period, interval).map((bucket, index) => {
    const [income, expense] = of(index, bucket)
    return { ...bucket, income: egp(income), expense: egp(expense), net: egp(income - expense) }
  })
  const [income, expense] = [sum(buckets.map((bucket) => bucket.income.amount)), sum(buckets.map((bucket) => bucket.expense.amount))]
  return { period, interval, totals: { income, expense, net: egp(income.amount - expense.amount) }, buckets }
}

type Moves = Partial<Record<Exclude<keyof CashFlow, 'start_balance' | 'end_balance'>, number>>
export function cashFlow(period: Days, start: number, of: (index: number, bucket: ReportBucket) => Moves, changes: Partial<CashFlowReport> = {}): CashFlowReport {
  const interval = changes.interval ?? 'month'
  const flow = (from: number, { opening_balances = 0, income = 0, expense = 0, loans_in = 0, loans_out = 0, moved_in = 0, moved_out = 0, rate_difference = 0 }: Moves): CashFlow => ({
    start_balance: egp(from),
    opening_balances: egp(opening_balances),
    income: egp(income),
    expense: egp(expense),
    loans_in: egp(loans_in),
    loans_out: egp(loans_out),
    moved_in: egp(moved_in),
    moved_out: egp(moved_out),
    rate_difference: egp(rate_difference),
    end_balance: egp(from + opening_balances + income - expense + loans_in - loans_out + moved_in - moved_out + rate_difference),
  })
  let balance = start
  const all: Required<Moves> = { opening_balances: 0, income: 0, expense: 0, loans_in: 0, loans_out: 0, moved_in: 0, moved_out: 0, rate_difference: 0 }
  const buckets = bucketsOf(period, interval).map((bucket, index) => {
    const moves = of(index, bucket)
    for (const key of Object.keys(all) as (keyof Moves)[]) all[key] += moves[key] ?? 0
    const made = flow(balance, moves)
    balance = made.end_balance.amount
    return { ...bucket, ...made }
  })
  return { period, interval, is_converted: false, missing_currencies: [], totals: flow(start, all), buckets, ...changes }
}

export const monthSummary: MonthSummary = {
  period: { from: '2026-12-01', to: '2026-12-22' },
  income: egp(1_845_000),
  expense: egp(1_243_000),
  net: egp(602_000),
  previous: { period: { from: '2026-11-01', to: '2026-11-22' }, income: egp(1_800_000), expense: egp(1_323_000), net: egp(477_000) },
}
export const emptyMonth: MonthSummary = { ...monthSummary, income: egp(0), expense: egp(0), net: egp(0) }

export const topCategories: TopCategories = {
  period: monthSummary.period,
  total: egp(1_243_000),
  categories: [
    { category: categoryOf(categoryIds.home), amount: egp(700_000), share: 5632 },
    { category: categoryOf(categoryIds.food), amount: egp(320_000), share: 2574 },
    { category: null, amount: egp(122_700), share: 987 },
    { category: categoryOf(categoryIds.fees), amount: egp(60_000), share: 483 },
    { category: categoryOf(categoryIds.other), amount: egp(30_000), share: 241 },
  ],
  rest: { count: 3, amount: egp(10_300), share: 83 },
}
export const noCategories: TopCategories = { ...topCategories, total: egp(0), categories: [], rest: null }

// --- the report somebody puts together ----------------------------------------------------------------------------------
export const groups: ReportGroup[] = [
  { key: 'category', name: 'Category' },
  { key: 'month', name: 'Month' },
  { key: 'contact', name: 'Contact' },
  { key: 'project', name: 'Project' },
]
const year: Days = { from: '2026-01-01', to: '2026-12-31' }
const only = (amount: number) => ({ amount: egp(amount), income: null, expense: null })
const spent = (name: string, amount: number, share: number, more: Partial<CustomEntry> = {}): CustomEntry => ({ type: 'record', id: `01k0000000000000000000${1000 + share}`, name, period: null, ...only(amount), share, ...more })
export const notCounted: CustomReport['not_counted'] = [
  { name: 'Lent', direction: 'out', amount: egp(500_000) },
  { name: 'Paid back to you', direction: 'in', amount: egp(200_000) },
  { name: 'Borrowed', direction: 'in', amount: egp(800_000) },
]

export const customSpending: CustomReport = {
  period: year,
  show: 'spending',
  by: groups[0]!,
  is_overlapping: false,
  total: only(30_800_000),
  entries: [
    spent('Rent', 10_800_000, 3506),
    spent('Groceries', 6_640_000, 2156),
    spent('School', 4_200_000, 1364),
    spent('Transport and car', 3_140_000, 1019),
    spent('Home bills', 2_580_000, 838),
    spent('Eating out', 2_190_000, 711),
    spent('Clothes', 1_250_000, 406),
  ],
  not_counted: notCounted,
}

export const customFlow: CustomReport = {
  period: { from: '2026-11-01', to: '2026-12-31' },
  show: 'flow',
  by: groups[1]!,
  is_overlapping: false,
  total: { amount: egp(900_000), income: egp(2_500_000), expense: egp(1_600_000) },
  entries: [
    { type: 'month', id: null, name: 'November 2026', period: { from: '2026-11-01', to: '2026-11-30' }, amount: egp(-100_000), income: egp(500_000), expense: egp(600_000), share: null },
    { type: 'month', id: null, name: 'December 2026', period: { from: '2026-12-01', to: '2026-12-31' }, amount: egp(1_000_000), income: egp(2_000_000), expense: egp(1_000_000), share: null },
  ],
  not_counted: [],
}

export const nothingCustom: CustomReport = { ...customSpending, total: only(0), entries: [], not_counted: [] }

export const queuedFile: ReportExport = {
  id: '01k00000000000000000000f11',
  report: 'custom',
  format: 'pdf',
  status: 'queued',
  file_name: 'spending-by-category-2026-01-01-to-2026-12-31.pdf',
  size: null,
  created_at: '2026-12-22T09:00:00Z',
  expires_at: null,
}
export const readyFile: ReportExport = { ...queuedFile, status: 'ready', size: 24_000, expires_at: '2026-12-23T09:00:00Z' }
