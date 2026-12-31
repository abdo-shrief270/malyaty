import type { Money } from '~/types/api'
import type { Transaction, TransactionLine, TransactionTemplate } from '#layers/transactions/app/types/transactions'
import * as shell from '../../../../tests/fixtures/data'
import { accounts, ids as accountIds } from '../../../accounts/tests/fixtures/accounts'
import { categories, ids as categoryIds } from '../../../categories/tests/fixtures/categories'

// Sample answers of /packages/contracts/openapi/transactions.yaml, checked against it by tests/contract.test.ts.

const id = (n: number): string => `01jtxn${String(n).padStart(20, '0')}`

export const ids = {
  lunch: id(1),
  salary: id(2),
  toSavings: id(3),
  inSavings: id(4),
  market: id(5),
  rent: id(6),
  gift: id(7),
  waiting: id(8),
  twice: id(9),
  hosting: id(10),
  hidden: id(11),
  coffee: id(30),
  monthly: id(31),
  save: id(32),
}

export const allKeys = ['transactions.view', 'transactions.create', 'transactions.update', 'transactions.delete', 'transactions.manage']
export const today = '2026-12-22'
export const egp = (amount: number): Money => ({ amount, currency: 'EGP' })
export const usd = (amount: number): Money => ({ amount, currency: 'USD' })

export const accountOf = (own: string) => {
  const found = accounts.find((item) => item.id === own)!
  return { id: found.id, name: found.name, type: found.type }
}
export const categoryOf = (own: string | null) => {
  const found = categories.find((item) => item.id === own)
  return found ? { id: found.id, name: found.name, icon: found.icon, color: found.color } : null
}
export const line = (own: string, category: string | null, amount: Money, changes: Partial<TransactionLine> = {}): TransactionLine => ({
  id: own,
  category: categoryOf(category),
  amount,
  base_amount: amount.currency === 'EGP' ? amount : null,
  project_id: null,
  department_id: null,
  cost_center_id: null,
  note: null,
  ...changes,
})

export const nothing = { update: false, post: false, submit: false, void: false, delete: false }
/** What its status lets who recorded it do. */
export const canOf = (status: Transaction['status']) => ({ update: status !== 'void', post: ['draft', 'pending'].includes(status), submit: status === 'draft', void: ['posted', 'pending'].includes(status), delete: status === 'draft' })

export const transaction = (own: string, amount: Money, changes: Partial<Transaction> & { category?: string | null } = {}): Transaction => {
  const { category = null, ...rest } = changes
  const status = rest.status ?? 'posted'
  return {
    id: own,
    type: 'expense',
    direction: 'out',
    status,
    account: accountOf(accountIds.cash),
    amount,
    fx_rate: amount.currency === 'EGP' ? '1.00000000' : '50.00000000',
    fx_typed: null,
    base_amount: amount.currency === 'EGP' ? amount : egp(amount.amount * 50),
    occurred_on: today,
    description: null,
    contact: null,
    branch_id: null,
    lines: [line(`${own.slice(0, 25)}L`, category, amount, amount.currency === 'EGP' ? {} : { base_amount: egp(amount.amount * 50) })],
    tags: [],
    attachments: [],
    counterpart: null,
    source: 'manual',
    visibility: 'workspace',
    owner_user_id: null,
    created_by: { id: shell.ids.user, name: 'Omar Adel' },
    voided_at: null,
    void_reason: null,
    in_use_by: null,
    can: canOf(status),
    created_at: '2026-12-22T08:00:00Z',
    updated_at: '2026-12-22T08:00:00Z',
    ...rest,
  }
}

/** Newest day first, as the API sends them. The first is planned: its day has not come. */
export const transactions: Transaction[] = [
  transaction(ids.rent, egp(650_000), { occurred_on: '2027-01-01', status: 'pending', description: 'January rent', category: categoryIds.rent, account: accountOf(accountIds.bank) }),
  transaction(ids.lunch, egp(12_550), { description: 'Lunch with Omar', category: categoryIds.eatingOut, tags: [{ id: categoryIds.work, name: 'work' }] }),
  transaction(ids.toSavings, egp(100_000), {
    type: 'transfer',
    account: accountOf(accountIds.bank),
    counterpart: { is_hidden: false, transaction_id: ids.inSavings, account: accountOf(accountIds.savings), amount: egp(100_000) },
  }),
  transaction(ids.inSavings, egp(100_000), {
    type: 'transfer',
    direction: 'in',
    account: accountOf(accountIds.savings),
    visibility: 'private',
    owner_user_id: shell.ids.user,
    counterpart: { is_hidden: false, transaction_id: ids.toSavings, account: accountOf(accountIds.bank), amount: egp(100_000) },
  }),
  transaction(ids.waiting, egp(45_000), { occurred_on: '2026-12-21', status: 'pending', description: 'Paint for the wall', category: categoryIds.home }),
  transaction(ids.market, egp(80_000), {
    occurred_on: '2026-12-21',
    description: 'Big market',
    lines: [line(id(51), categoryIds.groceries, egp(60_000)), line(id(52), categoryIds.home, egp(20_000), { note: 'Two lamps' })],
  }),
  transaction(ids.hosting, usd(2_000), { occurred_on: '2026-12-20', description: 'Hosting', account: accountOf(accountIds.dollars) }),
  transaction(ids.gift, egp(30_000), { occurred_on: '2026-12-20', status: 'draft', description: 'Gift for Mona' }),
  transaction(ids.twice, egp(5_000), { occurred_on: '2026-12-20', status: 'void', description: 'Coffee, twice', voided_at: '2026-12-20T10:00:00Z', void_reason: 'Recorded twice', category: categoryIds.eatingOut }),
  transaction(ids.salary, egp(1_845_050), { type: 'income', direction: 'in', occurred_on: '2026-12-15', description: 'December salary', category: categoryIds.salary, account: accountOf(accountIds.bank) }),
]

/** Its other side is in an account somebody else keeps to themselves. */
export const hidden = transaction(ids.hidden, egp(70_000), {
  type: 'transfer',
  account: accountOf(accountIds.bank),
  counterpart: { is_hidden: true, transaction_id: null, account: null, amount: null },
  fx_rate: null,
  base_amount: null,
  can: { ...canOf('posted'), update: false },
})

export const template = (own: string, name: string, payload: TransactionTemplate['payload'], changes: Partial<TransactionTemplate> = {}): TransactionTemplate => ({
  id: own,
  name,
  is_shared: false,
  is_favorite: false,
  sort: 1,
  payload,
  can: { update: true, share: true, delete: true },
  created_at: '2026-12-01T08:00:00Z',
  ...changes,
})

export const templates: TransactionTemplate[] = [
  template(ids.monthly, 'Rent', { type: 'expense', account_id: accountIds.bank, amount: egp(650_000), description: 'Rent', lines: [{ category_id: categoryIds.rent }] }, { is_shared: true, sort: 1 }),
  template(ids.save, 'Save a little', { type: 'transfer', from_account_id: accountIds.bank, to_account_id: accountIds.savings }, { sort: 2 }),
  template(ids.coffee, 'Coffee', { type: 'expense', account_id: accountIds.cash, amount: egp(4_500), lines: [{ category_id: categoryIds.eatingOut }] }, { is_favorite: true, sort: 3 }),
]
