import type { Money } from '~/types/api'

// The shapes of /packages/contracts/openapi/cost_centers.yaml. Keep them in step with the contract (tests/contract.test.ts).

export type CostCenterType = 'vehicle' | 'property' | 'equipment' | 'general'

export interface CostCenter {
  id: string
  type: CostCenterType
  name: string
  plate: string | null
  model: string | null
  /** The last reading, in kilometres. */
  odometer: { value: number; logged_on: string } | null
  is_archived: boolean
  can: { update: boolean; delete: boolean }
  created_at: string
}

export interface CostCenterInput {
  type: CostCenterType
  name: string
  plate: string | null
  model: string | null
}

export interface AssetLog {
  id: string
  logged_on: string
  odometer: number | null
  /** A decimal as text: `42`, `41.50`. */
  fuel_liters: string | null
  is_full_tank: boolean
  note: string | null
  /** Null when there is none, when it was cancelled, and when it is hidden from the caller. Which one is not said. `amount` is the part of `total` for this. */
  expense: { transaction_id: string; amount: Money; total: Money; status: 'pending' | 'posted' } | null
  can: { update: boolean; delete: boolean; cancel_transaction: boolean }
  created_at: string
}

export interface AssetLogFields {
  logged_on: string
  odometer: number | null
  fuel_liters: string | null
  is_full_tank: boolean
  note: string | null
}
/** With `amount` and `account_id` the expense is recorded too. */
export interface NewAssetLog extends AssetLogFields {
  amount?: Money
  account_id?: string
  category_id?: string
}

export type AssetReminderState = 'coming' | 'due' | 'late' | 'snoozed' | 'done'

export interface AssetReminder {
  id: string
  cost_center: { id: string; name: string; type: CostCenterType }
  title: string
  state: AssetReminderState
  due_on: string | null
  /** Negative when the day has passed. */
  days_left: number | null
  due_odometer: number | null
  /** Negative when it is passed. Null also when no odometer is known. */
  distance_left: number | null
  repeat_months: number | null
  repeat_distance: number | null
  /** What it is going to cost. Only shown. */
  amount: Money | null
  /** What pays for it, as far as the caller may see it. */
  scheduled_item: { id: string; title: string; amount: Money; next_on: string | null } | null
  last_done_on: string | null
  last_done_odometer: number | null
  snoozed_until: string | null
  can: { update: boolean; delete: boolean; complete: boolean }
  created_at: string
}

export interface AssetReminderInput {
  title: string
  due_on: string | null
  due_odometer: number | null
  repeat_months: number | null
  repeat_distance: number | null
  amount: Money | null
}

export type FuelMissing = 'too_few_full_tanks' | 'no_distance' | 'no_fuel_money' | null

export interface CostCenterSummary {
  cost_center: CostCenter
  period: { from: string; to: string }
  cost: Money
  /** The whole months before this one that the average is over, at most twelve. Null without one. */
  months: number
  average_per_month: Money | null
  /** The largest first. */
  categories: { category: { id: string; name: string; icon: string | null; color: string | null } | null; amount: Money }[]
  fuel: { distance: number; per_100_km: string | null; per_100_km_missing: FuelMissing; cost_per_km: Money | null; cost_per_km_missing: FuelMissing }
  /** What is not done, the nearest first. */
  reminders: AssetReminder[]
  /** The last five with litres. */
  fuel_logs: AssetLog[]
}

/** The widget `asset_reminders`: the nearest five, and how many there are. */
export interface AssetRemindersWidgetData {
  reminders: AssetReminder[]
  count: number
}
