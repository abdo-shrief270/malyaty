import type { Account, AccountTotals, Reconciliation } from '#layers/accounts/app/types/accounts'
import * as shell from '../../../../tests/fixtures/data'

// Sample answers of GET /accounts, checked against the contract in contract.test.ts.

const id = (n: number): string => `01jacct${String(n).padStart(19, '0')}`

export const ids = { cash: id(1), bank: id(2), savings: id(3), wallet: id(4), card: id(5), dollars: id(6), custody: id(7), oldBank: id(8), oldCard: id(9), unknown: id(99) }
export const sara = '01jtest0000000000000000002'

export const allKeys = ['accounts.view', 'accounts.create', 'accounts.update', 'accounts.delete', 'accounts.manage']
export const everything = { update: true, delete: true, archive: true, change_visibility: true, reconcile: true }
export const nothing = { update: false, delete: false, archive: false, change_visibility: false, reconcile: false }

export const account = (changes: Partial<Account> & { amount?: number } = {}): Account => {
  const { amount = 0, ...rest } = changes
  const currency = rest.currency ?? 'EGP'
  return {
    id: ids.cash,
    type: 'cash',
    name: 'Pocket',
    currency,
    opening_balance: { amount, currency },
    opening_on: '2026-12-01',
    current_balance: { amount, currency },
    institution: null,
    last_four: null,
    visibility: 'workspace',
    owner_user_id: null,
    holder: null,
    include_in_safe_to_spend: true,
    is_archived: false,
    sort: 1,
    can: everything,
    created_at: '2026-12-01T08:00:00Z',
    ...rest,
  }
}

export const accounts: Account[] = [
  account({ amount: 85_000 }),
  account({ id: ids.bank, type: 'bank', name: 'Salary', institution: 'CIB', last_four: '4821', amount: 1_845_050, opening_balance: { amount: 1_000_000, currency: 'EGP' }, sort: 2 }),
  account({ id: ids.savings, type: 'bank', name: 'Savings', institution: 'NBE', visibility: 'private', owner_user_id: shell.ids.user, amount: 6_000_000, include_in_safe_to_spend: false, sort: 3 }),
  account({ id: ids.wallet, type: 'wallet', name: 'Phone', amount: 32_000, sort: 4 }),
  account({ id: ids.card, type: 'credit_card', name: 'Gold card', institution: 'CIB', last_four: '0077', amount: -375_025, include_in_safe_to_spend: false, sort: 5 }),
  account({ id: ids.dollars, type: 'bank', name: 'Dollars', currency: 'USD', amount: 120_000, sort: 6 }),
  account({ id: ids.oldBank, type: 'bank', name: 'Old bank', is_archived: true, sort: 7 }),
  account({ id: ids.oldCard, type: 'credit_card', name: 'Old card', is_archived: true, sort: 8 }),
]

/** Only in a business workspace. */
export const custody = account({ id: ids.custody, type: 'custody', name: 'Site expenses', holder: { id: sara, name: 'Sara Nabil' }, amount: 500_000, include_in_safe_to_spend: false, can: { ...everything, change_visibility: false }, sort: 9 })

export const today = '2026-12-22'
export const egp = (amount: number) => ({ amount, currency: 'EGP' })
export const totals = (changes: Partial<AccountTotals> = {}): AccountTotals => ({
  assets: egp(14_469_650),
  debts: egp(-375_025),
  net: egp(14_094_625),
  is_converted: true,
  rates_on: '2026-12-22',
  missing_currencies: [],
  ...changes,
})

export const check = (changes: Partial<Reconciliation> = {}): Reconciliation => ({
  id: id(51),
  statement_on: '2026-12-15',
  statement_balance: egp(85_000),
  app_balance: egp(85_000),
  difference: egp(0),
  note: null,
  adjustment: null,
  created_by: { id: shell.ids.user, name: 'Omar Adel' },
  created_at: '2026-12-15T18:00:00Z',
  ...changes,
})

/** The last one first: one that waits, one that was cancelled, one that is recorded, one that matched. */
export const checks: Reconciliation[] = [
  check({ id: id(55), statement_on: '2026-12-21', statement_balance: egp(97_000), difference: egp(12_000), adjustment: { transaction_id: id(65), status: 'pending' } }),
  check({ id: id(54), statement_on: '2026-12-10', statement_balance: egp(80_000), difference: egp(-5_000), note: 'Counted twice', adjustment: { transaction_id: id(64), status: 'void' } }),
  check({ id: id(53), statement_on: '2026-12-05', statement_balance: egp(80_000), difference: egp(-5_000), adjustment: { transaction_id: id(63), status: 'posted' } }),
  check({ id: id(52), statement_on: '2026-12-01', created_by: null }),
]
