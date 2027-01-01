import type { Money } from '~/types/api'

// The shapes of /packages/contracts/openapi/credit_cards.yaml. A percentage is a decimal string.

export type CardRewardKind = 'cashback' | 'points'
export interface CardSettings {
  limit: Money
  /** Of the month; a shorter month has its last day. */
  statement_day: number
  due_day: number
  min_payment_percent: string
  monthly_interest_rate: string
  annual_fee: Money
  annual_fee_month: number | null
  late_fee: Money
  cash_advance_fee_percent: string
  reward_type: 'none' | CardRewardKind
  reward_rate: string
}
/** Replaces all settings. */
export type CardSettingsInput = CardSettings

export interface CardToPay {
  statement_id: string
  amount: Money
  /** Zero when that much was paid already. */
  minimum: Money
  due_on: string
  /** Below zero when the day has passed. */
  days_left: number
}

export interface Card {
  account: {
    id: string
    name: string
    institution: string | null
    last_four: string | null
    currency: string
    visibility: 'workspace' | 'private'
    is_archived: boolean
  }
  /** Null until somebody sets them: nothing else is known then but what is used. */
  settings: CardSettings | null
  used: Money
  /** Instalments that are still to come. */
  kept: Money
  /** Below zero when the limit is passed. */
  available: Money | null
  to_pay: CardToPay | null
  /** A part of `to_pay`. */
  overdue: Money | null
  open_period: { from: string; closes_on: string; spent: Money; estimated_cashback: Money | null } | null
  can: { update: boolean; pay: boolean; buy: boolean; record_fee: boolean }
}

export interface CardStatement {
  id: string
  period_start_on: string
  period_end_on: string
  due_on: string
  /** Below zero when more was paid than it owed. */
  balance: Money
  minimum: Money
  paid: Money
  left: Money
  status: 'open' | 'partial' | 'paid' | 'overdue'
  paid_on: string | null
}

export interface CardSuggestion {
  kind: 'late_fee' | 'interest' | 'annual_fee'
  statement_id: string | null
  amount: Money
}
export interface CardSuggestionInput {
  kind: CardSuggestion['kind']
  statement_id: string | null
  amount?: Money
  occurred_on: string
}

export interface CardReward {
  id: string
  kind: CardRewardKind
  /** Minor units for `cashback`, points for `points`. */
  value: number
  earned_on: string
  note: string | null
}
export type CardRewardInput = Omit<CardReward, 'id'>

/** The data of the widget `card_due`. */
export interface CardDueData {
  cards: Card[]
  count: number
}
