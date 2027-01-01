import type { Money } from '~/types/api'

// The shapes of /packages/contracts/openapi/holdings.yaml. Keep them in step with the contract (tests/contract.test.ts).

export type HoldingType = 'certificate' | 'deposit' | 'gold' | 'vehicle' | 'property' | 'equipment' | 'other'
export type HoldingVisibility = 'workspace' | 'private'
export type Metal = 'gold' | 'silver'
export type Karat = 18 | 21 | 22 | 24
export type PayoutFrequency = 'monthly' | 'quarterly' | 'yearly' | 'at_end'

export interface HoldingWorth {
  /** Null only for gold while no price is known. */
  amount: Money | null
  /** The same in the currency of the workspace. Null without an exchange rate. */
  base: Money | null
  basis: 'estimate' | 'purchase' | 'price'
  /** The day of the estimate, of the purchase or of the price. */
  on: string | null
  price_per_gram: Money | null
}

export interface HoldingPayout {
  frequency: PayoutFrequency
  /** Null when it cannot be worked out. */
  amount: Money | null
  /** False when the amount was worked out. */
  is_typed: boolean
  next_on: string | null
  /** Null when none was chosen, and when it is hidden from the caller. */
  account: { id: string; name: string } | null
  status: 'planned' | 'not_planned' | 'incomplete' | 'module_off' | 'ended'
  scheduled_item_id: string | null
}

export interface Holding {
  id: string
  type: HoldingType
  name: string
  visibility: HoldingVisibility
  currency: string
  worth: HoldingWorth
  /** As text: `"12.5"`. */
  grams: string | null
  karat: number | null
  purchase_amount: Money | null
  purchased_on: string | null
  /** In percent a year, as text: `"18"`. */
  return_rate: string | null
  matures_on: string | null
  payout: HoldingPayout | null
  is_zakatable: boolean
  is_archived: boolean
  ended_on: string | null
  can: { update: boolean; delete: boolean; change_visibility: boolean }
  created_at: string
}

export interface HoldingInput {
  type: HoldingType
  name: string
  visibility: HoldingVisibility
  worth: Money
  grams: string
  karat: number
  purchase_amount: Money | null
  purchased_on: string | null
  is_zakatable: boolean
  return_rate: string | null
  payout_frequency: PayoutFrequency | null
  payout_amount: Money | null
  payout_account_id: string | null
  matures_on: string | null
  plan_payouts: boolean
}
export type HoldingChanges = Partial<Omit<HoldingInput, 'type' | 'worth'>> & { is_archived?: boolean; ended_on?: string }

export interface HoldingValuation {
  id: string
  valued_on: string
  amount: Money
  created_at: string
}

export interface MetalPrice {
  metal: Metal
  karat: number
  price_per_gram: Money | null
  price_on: string | null
  /** `feed` is the world price, `own` was typed in this workspace. */
  source: 'feed' | 'own' | null
  worth: Money | null
}

export interface NetWorthPoint {
  on: string
  net: Money
  assets: Money
  liabilities: Money
}

export interface NetWorthChange {
  amount: Money
  since: string
}

export interface OwnedLine {
  kind: 'accounts' | HoldingType
  count: number
  amount: Money
  /** The holding itself when the line is of a single one. */
  holding: Holding | null
}

export interface OwedLine {
  /** `account`, `due`, `scheduled` (a loan or something paid in parts), `more`, or one that is not known here. */
  kind: string
  id: string | null
  name: string | null
  person: string | null
  account_type: string | null
  due_on: string | null
  payments_left: number | null
  count: number
  amount: Money
}

/** What a role may not show somebody. */
export type WorthPart = 'accounts' | 'dues' | 'scheduled'

export interface NetWorth {
  on: string
  net: Money
  assets: Money
  liabilities: Money
  change: NetWorthChange | null
  owns: OwnedLine[]
  owes: OwedLine[]
  missing_currencies: string[]
  without_price: { id: string; name: string }[]
  leaves_out: WorthPart[]
}

export interface NetWorthHistory {
  data: NetWorthPoint[]
  meta: { currency: string; missing_currencies: string[]; without_price: { id: string; name: string }[] }
}

/** The widget `net_worth`. */
export interface NetWorthWidgetData {
  net: Money
  assets: Money
  liabilities: Money
  change: NetWorthChange | null
  points: NetWorthPoint[]
  missing_currencies: string[]
  without_price: { id: string; name: string }[]
}
