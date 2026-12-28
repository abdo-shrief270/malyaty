import type { AccountType } from '../types/accounts'

/**
 * How the real balance of an account compares with the one in the app, for the sentences under `accounts.check`:
 * `more` and `less` than the app has, on a credit card what is owed (`owe_more`, `owe_less`), or what the bank owes when
 * both say so (`ahead_more`, `ahead_less`).
 *
 *   size   how far apart they are: two balances can differ by more than a number holds exactly
 *   goes   what the correction is recorded as; null when they are the same
 */
export type CheckWords = 'same' | 'more' | 'less' | 'owe_more' | 'owe_less' | 'ahead_more' | 'ahead_less'
export interface BalanceCheck {
  words: CheckWords
  size: bigint
  goes: 'income' | 'expense' | null
}

export function compareBalances(type: AccountType, real: number, app: number): BalanceCheck {
  const difference = BigInt(real) - BigInt(app)
  if (difference === 0n) return { words: 'same', size: 0n, goes: null }
  const isHigher = difference > 0n
  const size = isHigher ? difference : -difference
  const goes = isHigher ? 'income' : 'expense'
  if (type !== 'credit_card') return { words: isHigher ? 'more' : 'less', size, goes }
  if (real >= 0 && app >= 0) return { words: isHigher ? 'ahead_more' : 'ahead_less', size, goes }
  return { words: isHigher ? 'owe_less' : 'owe_more', size, goes }
}
