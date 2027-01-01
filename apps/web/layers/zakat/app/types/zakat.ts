import type { Money } from '~/types/api'

// The shapes of /packages/contracts/openapi/zakat.yaml. Keep them in step with the contract (tests/contract.test.ts).

export type NisabBasis = 'gold' | 'silver'
export type ZakatCalendar = 'hijri' | 'gregorian'
/** `scheduled_item`: a loan or something paid in parts. */
export type ZakatChoiceType = 'account' | 'holding' | 'due' | 'scheduled_item'

export interface HijriDate {
  year: number
  /** One to twelve, nine is Ramadan. */
  month: number
  day: number
  text: string
}

export interface ZakatNisab {
  basis: NisabBasis
  grams: number
  karat: number
  price_per_gram: Money
  price_on: string
  amount: Money
}

export interface ZakatItem {
  type: ZakatChoiceType
  id: string
  name: string
  person: string | null
  due_on: string | null
  grams: string | null
  karat: number | null
  amount: Money
}

export interface ZakatGroup {
  /** `accounts`, a type of holding, `receivables`; or what is taken off: `owed_accounts`, `payables`. */
  kind: string
  count: number
  amount: Money
  /** Only in the estimate of today. */
  items?: ZakatItem[]
}

export interface ZakatPayment {
  id: string
  /** In the currency of the account. */
  amount: Money
  /** In the currency of the workspace. */
  base: Money
  paid_on: string
  /** False while it waits for an approval. */
  counts: boolean
  account: { id: string; name: string } | null
  transaction_id: string | null
}

export interface ZakatCalculation {
  id: string
  is_estimate: true
  calculated_on: string
  due_on: string
  calendar: ZakatCalendar
  due_on_hijri: HijriDate
  nisab_basis: NisabBasis
  nisab: Money
  zakatable: Money
  due: Money
  paid: Money
  waiting: Money
  left: Money
  is_paid: boolean
  counted: ZakatGroup[]
  deducted: ZakatGroup[]
  payments: ZakatPayment[]
  created_at: string
}

export interface ZakatEstimate {
  is_estimate: true
  has_profile: boolean
  calculated_on: string
  counted: ZakatGroup[]
  deducted: ZakatGroup[]
  zakatable: Money
  /** Null while no price of the metal is known, and so are `is_due` and `due`. */
  nisab: ZakatNisab | null
  is_due: boolean | null
  rate_percent: '2.5' | '2.577'
  due: Money | null
  calendar: ZakatCalendar
  due_on: string | null
  due_on_hijri: HijriDate | null
  calculation: ZakatCalculation | null
  missing_currencies: string[]
  without_price: { id: string; name: string }[]
}

export interface ZakatChoice {
  type: ZakatChoiceType
  id: string
  name: string
  kind: string
  amount: Money | null
  is_deducted: boolean
  counts: boolean
  by_default: boolean
}

export interface ZakatProfile {
  is_saved: boolean
  nisab_basis: NisabBasis
  calendar: ZakatCalendar
  hawl_starts_on: string | null
  hawl_starts_on_hijri: HijriDate | null
  choices: ZakatChoice[]
}

export interface ZakatProfileInput {
  nisab_basis?: NisabBasis
  calendar?: ZakatCalendar
  hawl_starts_on?: string | null
  choices?: { type: ZakatChoiceType; id: string; counts: boolean }[]
}

export interface ZakatPaymentInput {
  account_id: string
  amount?: Money
  occurred_on: string
}
