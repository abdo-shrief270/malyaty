import type { Category } from '#layers/categories/app/types/categories'
import type { BudgetCategory, BudgetMonthOf, Envelope } from '../types/budgets'

// What the page that sets up a plan holds while somebody types.

export const DEFAULT_THRESHOLDS = [80, 100]

export interface PlanRow {
  category: BudgetCategory
  amount: number | null
  /** What is typed is no amount. */
  invalid: boolean
  /** What is planned already. Null for one that was added here. */
  saved: number | null
  rollover: boolean
  thresholds: number[]
}

export const newPlanRow = ({ id, name, icon, color, is_archived, parent_id }: BudgetCategory | Category): PlanRow => ({
  category: { id, name, icon, color, is_archived, parent_id },
  amount: null,
  invalid: false,
  saved: null,
  rollover: false,
  thresholds: DEFAULT_THRESHOLDS,
})

/** The limits there are. The amount is the present one. */
export const limitRows = (budgets: BudgetMonthOf[]): PlanRow[] =>
  budgets.flatMap(({ budget }) => (budget.category ? [{ category: budget.category, amount: budget.amount.amount, invalid: false, saved: budget.amount.amount, rollover: budget.rollover, thresholds: budget.alert_thresholds }] : []))

export const envelopeRows = (envelopes: Envelope[]): PlanRow[] =>
  envelopes.map(({ category, amount, rollover }) => ({ category, amount: amount.amount, invalid: false, saved: amount.amount, rollover, thresholds: DEFAULT_THRESHOLDS }))

/** The categories somebody may want to start with: the main ones money went to last month, or else the first ones. */
export function suggestedRows(categories: Category[], spent: ReadonlyMap<string, unknown> | null): PlanRow[] {
  const main = categoryTree(categories, 'expense')
    .map((node) => node.category)
    .filter((category) => !category.is_archived && category.is_counted)
  const used = main.filter((category) => spent?.has(category.id))
  return (used.length ? used : main.slice(0, 6)).map(newPlanRow)
}

/**
 * A newer answer of the API under what somebody is typing: a row they did not touch follows it, and one that is new there comes in.
 * Gives the ones that got an amount this way, such as limits of an earlier time that are back.
 */
export function followPlan(rows: PlanRow[], removed: PlanRow[], now: PlanRow[]): PlanRow[] {
  const news = new Map(now.map((row) => [row.category.id, row]))
  const back: PlanRow[] = []
  for (const row of [...rows, ...removed]) {
    const saved = news.get(row.category.id)
    news.delete(row.category.id)
    if (!rowChanged(row)) {
      if (row.saved === null && saved) back.push(row)
      row.amount = saved?.amount ?? null
    }
    row.saved = saved?.saved ?? null
    if (saved) Object.assign(row, { rollover: saved.rollover, thresholds: saved.thresholds, category: saved.category })
  }
  const added = [...news.values()]
  rows.push(...added)
  return [...back, ...added]
}

export const rowChanged = (row: PlanRow): boolean => row.invalid || row.amount !== row.saved

/** Null when it is not the same for all. */
export type PlanSwitch = boolean | null
export function commonSwitch(rows: PlanRow[], isOn: (row: PlanRow) => boolean, fallback: boolean): PlanSwitch {
  const kept = rows.filter((row) => row.saved !== null)
  if (!kept.length) return fallback
  const first = isOn(kept[0]!)
  return kept.every((row) => isOn(row) === first) ? first : null
}

/** The alerts of a row after the two switches: what else it had, set by another client, stays. */
export function thresholdsWith(row: Pick<PlanRow, 'thresholds'>, near: PlanSwitch, used: PlanSwitch): number[] {
  const wanted = [
    [80, near],
    [100, used],
  ] as const
  const own = row.thresholds.filter((percent) => ![80, 100].includes(percent))
  return [...own, ...wanted.flatMap(([percent, isOn]) => ((isOn ?? row.thresholds.includes(percent)) ? [percent] : []))].sort((a, b) => a - b)
}
