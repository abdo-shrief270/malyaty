import type { Money } from '~/types/api'

// The shapes of /packages/contracts/openapi/planning.yaml.

export type ScenarioAdjustment =
  | { type: 'purchase'; title?: string | null; on: string; amount: Money }
  /** `from` is a month. */
  | { type: 'change_item'; item_id: string; from: string; amount: Money }
  | { type: 'leave_out'; item_id: string }
  | { type: 'monthly'; title?: string | null; direction: 'in' | 'out'; on: string; amount: Money }

export interface ScenarioLowest {
  on: string
  balance: Money
  next_income: { on: string; title: string | null } | null
}
/** With the changes less without them. */
export interface ScenarioDifference {
  lowest: Money
  end: Money
}
export type ScenarioIgnored = { index: number; reason: 'item_missing' | 'day_passed' | 'rate_missing' | 'not_counted' }[]

export interface ScenarioOutcome {
  lowest: ScenarioLowest
  difference: ScenarioDifference
  ignored: ScenarioIgnored
}

export interface Scenario {
  id: string
  name: string
  adjustments: ScenarioAdjustment[]
  /** The ones that the member still sees. */
  items: { id: string; title: string }[]
  /** Only in the list. */
  outcome: ScenarioOutcome | null
  can: { update: boolean; delete: boolean }
  created_at: string
}

export interface ScenarioView {
  from: string
  to: string
  points: { on: string; balance: Money; with_changes: Money }[]
  lowest: ScenarioLowest
  lowest_with_changes: ScenarioLowest
  difference: ScenarioDifference
  everyday: { per_day: Money; from: string; to: string } | null
  ignored: ScenarioIgnored
  missing_currencies: string[]
}
