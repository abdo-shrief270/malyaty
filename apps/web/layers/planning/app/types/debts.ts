import type { Money } from '~/types/api'

// `DebtPlan` of /packages/contracts/openapi/planning.yaml. Months are written `2027-09`.

export type DebtMethod = 'avalanche' | 'snowball'
export type DebtPart = 'credit_cards' | 'scheduled' | 'dues'
export interface DebtRecord {
  type: 'credit_card' | 'scheduled_item' | 'due'
  id: string
}

export interface PlannedDebt {
  record: DebtRecord
  kind: 'card' | 'loan' | 'installment' | 'card_installment' | 'borrowed' | 'other'
  name: string
  contact_name: string | null
  left: Money
  /** Null when it has no interest, and for a card nobody has added the terms of yet. */
  rate: { percent: string; per: 'month' | 'year'; method: 'flat' | 'reducing' | null } | null
  ends_on: string | null
  problem: 'never_ends' | 'no_payment' | null
}

export interface DebtPlan {
  method: DebtMethod
  extra: Money
  starts_on: string
  ends_on: string | null
  owed: Money
  /** These three are null when a debt never ends. */
  interest: Money | null
  interest_of_least: Money | null
  kept: Money | null
  first: { record: DebtRecord; reason: 'most_expensive' | 'smallest' } | null
  /** In the order in which they get the extra money. */
  debts: PlannedDebt[]
  without_rate: { record: DebtRecord; name: string; left: Money }[]
  leaves_out: DebtPart[]
}
