import type { Category, Tag } from '#layers/categories/app/types/categories'

// Sample answers of /packages/contracts/openapi/categories.yaml, checked against it by tests/contract.test.ts.

const id = (n: number): string => `01jcat${String(n).padStart(20, '0')}`

export const ids = {
  food: id(1),
  groceries: id(2),
  eatingOut: id(3),
  home: id(4),
  rent: id(5),
  fees: id(6),
  interest: id(7),
  other: id(8),
  oldHobby: id(9),
  oldLessons: id(10),
  oldTaxi: id(11),
  salary: id(20),
  bonus: id(21),
  lent: id(30),
  paidForOthers: id(31),
  borrowed: id(32),
  eid: id(40),
  aswan: id(41),
  work: id(42),
}

const all = { update: true, archive: true, delete: true }
const category = (own: string, name: string, changes: Partial<Category> = {}): Category => ({
  id: own,
  parent_id: null,
  kind: 'expense',
  name,
  icon: null,
  color: null,
  budget_group: null,
  system_key: null,
  is_counted: true,
  is_archived: false,
  sort: 1,
  can: all,
  created_at: '2026-12-01T08:00:00Z',
  ...changes,
})

const system = { update: true, archive: false, delete: false }

/** As an owner sees them, in the order of the API. */
export const categories: Category[] = [
  category(ids.food, 'Food', { icon: 'utensils', color: '#C2410C', budget_group: 'needs', sort: 1 }),
  category(ids.groceries, 'Groceries', { parent_id: ids.food, icon: 'shopping-cart', color: '#C2410C', budget_group: 'needs', sort: 1 }),
  category(ids.oldTaxi, 'Snacks', { parent_id: ids.food, icon: 'gift', sort: 2, is_archived: true }),
  category(ids.eatingOut, 'Eating out', { parent_id: ids.food, icon: 'an-icon-of-tomorrow', color: '#C2410C', budget_group: 'wants', sort: 3 }),
  category(ids.home, 'Home', { icon: 'house', color: '#1D55E8', budget_group: 'needs', sort: 2 }),
  category(ids.rent, 'Rent', { parent_id: ids.home, icon: 'key', color: '#1D55E8', budget_group: 'needs' }),
  category(ids.oldHobby, 'Hobbies', { icon: 'ticket', sort: 3, is_archived: true }),
  category(ids.oldLessons, 'Guitar lessons', { parent_id: ids.oldHobby, icon: 'music', is_archived: true }),
  category(ids.fees, 'Bank and card fees', { icon: 'landmark', color: '#525E76', budget_group: 'needs', system_key: 'bank_fees', sort: 4, can: system }),
  category(ids.interest, 'Credit card interest', { parent_id: ids.fees, icon: 'percent', color: '#525E76', budget_group: 'needs', system_key: 'card_interest', can: system }),
  category(ids.other, 'Other expenses', { sort: 5 }),
  category(ids.salary, 'Salary', { kind: 'income', icon: 'banknote', color: '#0B6B45' }),
  category(ids.bonus, 'Bonuses', { kind: 'income', parent_id: ids.salary, icon: 'sparkles' }),
]

const apart = { is_counted: false, can: system }
/** Money that only changes hands: the app records in them, nobody chooses them. */
export const uncounted: Category[] = [
  category(ids.lent, 'Lent', { icon: 'hand-coins', system_key: 'loan_lent', sort: 6, ...apart }),
  category(ids.paidForOthers, 'Paid for others', { system_key: 'paid_for_others', sort: 7, ...apart }),
  category(ids.borrowed, 'Borrowed', { kind: 'income', system_key: 'loan_borrowed', sort: 8, ...apart }),
]

const tag = (own: string, name: string): Tag => ({ id: own, name, can: { update: true, delete: true }, created_at: '2026-12-01T08:00:00Z' })
export const tags: Tag[] = [tag(ids.aswan, 'Aswan trip'), tag(ids.eid, 'Eid'), tag(ids.work, 'Work')]

export const allKeys = ['view', 'create', 'update', 'delete', 'manage'].map((action) => `categories.${action}`)
