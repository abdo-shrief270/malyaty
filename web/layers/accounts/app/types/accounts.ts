// Shapes of /contracts/openapi/accounts.yaml. Keep them in step with the contract (tests/contract.test.ts).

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
