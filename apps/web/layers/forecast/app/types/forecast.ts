import type { Money } from '~/types/api'

// The shapes of /packages/contracts/openapi/forecast.yaml.

export type ForecastGroup = 'income' | 'bills' | 'card' | 'gameya' | 'loans' | 'dues' | 'goals' | 'waiting'

/** Money that is expected to move on a day. */
export interface ForecastMovement {
  /** Never before today. */
  on: string
  /** Before `on` when it is late. */
  planned_on: string
  direction: 'in' | 'out'
  amount: Money
  worth: Money | null
  group: ForecastGroup
  kind: string
  title: string | null
  contact: { id: string; name: string } | null
  /** Null when it is open, and for an account that was closed. */
  account_id: string | null
  /** Of a card the id of its account, as in the page of the card. */
  record: { type: string; id: string }
  scheduled_item_id: string | null
  is_estimate: boolean
  /** False in an account that does not count, such as a card, and without a rate. */
  counts: boolean
}

export interface SafeToSpend {
  /** Below zero when what is there is not enough. */
  amount: Money
  in_accounts: Money
  goes_out: Money
  groups: { group: ForecastGroup; amount: Money; count: number }[]
  until: { on: string; reason: 'income' | 'month_end'; title: string | null }
  days: number
  per_day: Money
  /** Due and not confirmed, such as the salary on payday: not in `amount`. */
  waiting_income: ForecastMovement[]
  coming_up: ForecastMovement[]
  missing_currencies: string[]
}

export interface ForecastLowest {
  on: string
  balance: Money
  next_income: { on: string; title: string | null } | null
}

export interface ForecastPoint {
  on: string
  balance: Money
}

export interface Forecast {
  from: string
  to: string
  in_accounts: Money
  points: ForecastPoint[]
  lowest: ForecastLowest
  months: { month: string; money_in: Money; money_out: Money; everyday: Money; balance: Money }[]
  /** Null when it was not asked for, and without `transactions.view`. */
  everyday: { per_day: Money; from: string; to: string } | null
  missing_currencies: string[]
}

export interface ForecastSettings {
  card_payment: 'full' | 'minimum'
  with_goals: boolean
  can: { update: boolean }
}
