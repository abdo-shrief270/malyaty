import type { Contact, Due } from '#layers/contacts/app/types/contacts'
import type { Money } from '~/types/api'
import { ids as accountIds } from '../../../accounts/tests/fixtures/accounts'
import { ids as categoryIds } from '../../../categories/tests/fixtures/categories'
import { contact, due, payment } from '../../../contacts/tests/fixtures/contacts'
import { accountOf, transaction } from '../../../transactions/tests/fixtures/transactions'

// The people of the agreed pictures, and what is open with them, in the shapes of /packages/contracts/openapi/people_ledger.yaml.

const id = (n: number): string => `01jppl${String(n).padStart(20, '0')}`

export const ids = {
  karim: id(1),
  sara: id(2),
  youssef: id(3),
  hany: id(4),
  /** Karim borrowed it. */
  lent: id(10),
  /** Hany lent it, long ago. */
  borrowed: id(11),
  saraPart: id(12),
  youssefPart: id(13),
  lentMoney: id(20),
  dinnerMoney: id(21),
  dinner: id(30),
}
export const peopleKeys = ['people_ledger.view', 'people_ledger.create', 'people_ledger.delete']
export const splitKeys = ['shared_expenses.view', 'shared_expenses.create', 'shared_expenses.update', 'shared_expenses.delete', 'shared_expenses.manage']

export const egp = (amount: number): Money => ({ amount, currency: 'EGP' })
export const usd = (amount: number): Money => ({ amount, currency: 'USD' })

export type Words = 'en' | 'ar'
export const words = {
  en: { karim: 'Karim', sara: 'Sara', youssef: 'Youssef', hany: 'Hany', dinner: 'Dinner by the Nile', lent: 'Money lent', borrowed: 'Money borrowed' },
  ar: { karim: 'كريم', sara: 'سارة', youssef: 'يوسف', hany: 'هاني', dinner: 'عشاء على النيل', lent: 'مبلغ أقرضته', borrowed: 'مبلغ اقترضته' },
}

export const contacts = (words_: Words): Contact[] => (['karim', 'sara', 'youssef', 'hany'] as const).map((who) => contact(ids[who], words[words_][who], { is_person: true }))

const ofSplit = { update: false, cancel: false, delete: false, settle: true }
export function dues(language: Words): Due[] {
  const say = words[language]
  const of = (own: string, who: 'karim' | 'sara' | 'youssef' | 'hany', title: string, changes: Partial<Due>): Due => ({ ...due(own, '01jcon00000000000000000001', title, changes), contact: { id: ids[who], name: say[who] } })
  const share = { kind: 'shared_expense', amount: egp(45_000), origin: { type: 'shared_expense', id: ids.dinner }, can: ofSplit } as const
  return [
    of(ids.lent, 'karim', say.lent, { kind: 'loan', amount: egp(500_000), settled: egp(200_000), status: 'partial', due_on: '2027-02-01', payments: [payment(id(40), egp(200_000), { occurred_on: '2026-12-10', transaction_id: null, is_hidden: true })] }),
    of(ids.saraPart, 'sara', say.dinner, share),
    of(ids.youssefPart, 'youssef', say.dinner, share),
    of(ids.borrowed, 'hany', say.borrowed, { kind: 'loan', direction: 'payable', amount: egp(800_000), settled: egp(300_000), status: 'partial', due_on: '2027-03-01', payments: [payment(id(41), egp(300_000), { occurred_on: '2026-12-01', transaction_id: null, is_hidden: true })] }),
  ]
}

export const held = { update: true, post: false, submit: false, void: false, delete: false }
/** What moved: the money Karim got, and the dinner that was paid for three. */
export const transactions = (language: Words) => [
  transaction(ids.dinnerMoney, egp(135_000), { occurred_on: '2026-12-19', description: words[language].dinner, category: categoryIds.eatingOut, account: accountOf(accountIds.cash), in_use_by: { module: 'shared_expenses', message: 'This expense is shared with others.' }, can: held }),
  transaction(ids.lentMoney, egp(500_000), { occurred_on: '2026-11-20', description: words[language].lent, contact: { id: ids.karim, name: words[language].karim }, in_use_by: { module: 'people_ledger', message: 'This transaction belongs to a loan.' }, can: held }),
]
