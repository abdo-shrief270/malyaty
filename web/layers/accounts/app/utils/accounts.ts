import type { Account, AccountChanges, AccountType } from '../types/accounts'

/** The order accounts are listed in: their position, then the older first. An id sorts by its age. */
export const orderAccounts = (accounts: Account[]): Account[] => [...accounts].sort((a, b) => a.sort - b.sort || (a.id < b.id ? -1 : 1))

const groups = [
  { key: 'money', types: ['cash', 'bank'] },
  { key: 'wallets', types: ['wallet'] },
  { key: 'cards', types: ['credit_card'] },
  { key: 'custody', types: ['custody'] },
] as const satisfies { key: string; types: AccountType[] }[]

export interface AccountGroup {
  key: (typeof groups)[number]['key']
  accounts: Account[]
}

/** The accounts in groups a person understands, each in its order; a group without accounts is left out. */
export function groupAccounts(accounts: Account[]): AccountGroup[] {
  const ordered = orderAccounts(accounts)
  return groups
    .map(({ key, types }) => ({ key, accounts: ordered.filter((account) => (types as readonly AccountType[]).includes(account.type)) }))
    .filter((group) => group.accounts.length > 0)
}

const icons: Record<AccountType, string> = { cash: 'banknote', bank: 'landmark', wallet: 'smartphone', credit_card: 'credit-card', custody: 'briefcase' }

/** The name of the icon of a type, in the registry of the shell. */
export const accountIcon = (type: AccountType): string => icons[type]

/**
 * What a balance says besides its number. On a credit card a negative balance is what is owed, and one above zero was
 * paid too much; anywhere else a negative one is below zero.
 */
export type BalanceState = 'owed' | 'settled' | 'ahead' | 'below' | 'plain'

export function balanceState(type: AccountType, amount: number): BalanceState {
  if (type === 'credit_card') return amount < 0 ? 'owed' : amount > 0 ? 'ahead' : 'settled'
  return amount < 0 ? 'below' : 'plain'
}

/** The number to show with the words: what is owed is said, not shown as a minus. */
export const shownBalance = (type: AccountType, amount: number): number => (balanceState(type, amount) === 'owed' ? -amount : amount)

/** Whether an account is as a change wanted it: how to tell that it was made when its answer got lost. */
export const isAsWanted = (account: Account, wanted: Partial<AccountChanges>): boolean =>
  Object.entries(wanted).every(([key, value]) => {
    const now = account[key as keyof AccountChanges]
    // Money field by field, whatever their order in the answer.
    if (value && typeof value === 'object') return typeof now === 'object' && now?.amount === value.amount && now.currency === value.currency
    return now === value
  })

const westernDigits = (text: string): string =>
  text.replace(/[٠-٩]/g, (digit) => String(digit.charCodeAt(0) - 0x0660)).replace(/[۰-۹]/g, (digit) => String(digit.charCodeAt(0) - 0x06f0))

/** The last four digits as the API takes them, in Western digits; null when what is typed is anything else. */
export function readLastFour(text: string): string | null {
  const digits = westernDigits(text).replace(/\s/g, '')
  return /^\d{4}$/.test(digits) ? digits : null
}

/** Whether a text has so many digits that it holds a card or account number: that must not leave the browser. */
export const holdsAccountNumber = (text: string): boolean => (text.match(/\p{Nd}/gu) ?? []).length >= 8

/** Whether an account fits what somebody types to find it. `typeName` is the word of its type in the page's language. */
export function accountMatches(account: Account, query: string, typeName: string): boolean {
  const digits = westernDigits(query).trim()
  const words = [account.name, account.institution, account.holder?.name, account.currency, typeName].filter(Boolean).join(' ')
  return nameMatches(words, query) || (/^\d+$/.test(digits) && !!account.last_four?.includes(digits))
}

/** keepFocus() on the first of these that is on the page: in this order, not in that of the page. */
export async function keepFocusOn(...selectors: string[]): Promise<void> {
  await nextTick()
  const there = selectors.find((selector) => document.querySelector(selector))
  if (there) await keepFocus(there)
}
