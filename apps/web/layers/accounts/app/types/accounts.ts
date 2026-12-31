import type { TypedRate } from '#layers/transactions/app/types/transactions'

// Shapes of /packages/contracts/openapi/accounts.yaml. Keep them in step with the contract (tests/contract.test.ts).

export type AccountType = 'cash' | 'bank' | 'wallet' | 'credit_card' | 'custody'
export type AccountVisibility = 'workspace' | 'private'

/** An integer in minor units with its currency. */
export interface AccountMoney {
  amount: number
  currency: string
}

export interface Account {
  id: string
  type: AccountType
  name: string
  currency: string
  opening_balance: AccountMoney
  opening_on: string
  /** In the account's currency. What is owed on a credit card is a negative number. */
  current_balance: AccountMoney
  institution: string | null
  last_four: string | null
  visibility: AccountVisibility
  owner_user_id: string | null
  /** Who holds the money of a custody. */
  holder: { id: string; name: string } | null
  include_in_safe_to_spend: boolean
  is_archived: boolean
  sort: number
  can: { update: boolean; delete: boolean; archive: boolean; change_visibility: boolean; reconcile: boolean }
  created_at: string
}

/** What the accounts in use come to, in the workspace's base currency. */
export interface AccountTotals {
  assets: AccountMoney
  /** A negative number, or zero. */
  debts: AccountMoney
  net: AccountMoney
  is_converted: boolean
  rates_on: string | null
  /** Currencies whose accounts are not in the totals. */
  missing_currencies: string[]
}

export interface AccountPage {
  data: Account[]
  meta: { next_cursor: string | null; totals: AccountTotals }
}

/** What can be changed later; the type and the holder are chosen once. */
export interface AccountChanges {
  name: string
  currency: string
  opening_balance: AccountMoney
  opening_on: string
  institution: string | null
  last_four: string | null
  visibility: AccountVisibility
  include_in_safe_to_spend: boolean
}

export interface AccountInput extends Partial<AccountChanges> {
  type: AccountType
  name: string
  currency: string
  holder_user_id?: string
}

/** The correction of an earlier comparison that is not in the balance yet. */
export interface WaitingAdjustment {
  transaction_id: string
  status: 'draft' | 'pending'
  statement_on: string
  difference: AccountMoney
}

/** What the app has at the end of a day, signed as `current_balance`. */
export interface AccountBalanceOnDay {
  on: string
  balance: AccountMoney
  waiting_adjustment: WaitingAdjustment | null
}

/** One comparison of the app's balance with the real one. */
export interface Reconciliation {
  id: string
  statement_on: string
  statement_balance: AccountMoney
  app_balance: AccountMoney
  /** The real one minus the app's. */
  difference: AccountMoney
  note: string | null
  /** The transaction that records the difference. Null when there was none, or when the transaction is gone. */
  adjustment: { transaction_id: string; status: 'draft' | 'pending' | 'posted' | 'void' } | null
  created_by: { id: string; name: string } | null
  created_at: string
}

export interface ReconciliationInput {
  statement_balance: AccountMoney
  /** What the person compared with, so that nobody corrects an entry away that came in between. */
  app_balance: AccountMoney
  statement_on: string
  note?: string | null
  category_id?: string | null
  fx_typed?: TypedRate
}
