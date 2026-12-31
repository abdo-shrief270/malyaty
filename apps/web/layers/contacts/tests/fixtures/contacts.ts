import type { Money } from '~/types/api'
import type { Contact, ContactBalance, Due, DuePayment } from '#layers/contacts/app/types/contacts'
import * as shell from '../../../../tests/fixtures/data'

// Sample answers of /packages/contracts/openapi/contacts.yaml, checked against it by tests/contract.test.ts.

const id = (n: number): string => `01jcon${String(n).padStart(20, '0')}`

export const ids = {
  ahmed: id(1),
  delta: id(2),
  mona: id(3),
  sara: id(4),
  old: id(5),
  dinner: id(20),
  kitchen: id(21),
  website: id(22),
  invoice: id(23),
  paper: id(24),
  settled: id(25),
  forgiven: id(26),
  firstPart: id(40),
  taxiPaid: id(41),
  /** Of the transaction behind the first part. */
  moved: id(60),
}

export const contactKeys = ['contacts.view', 'contacts.create', 'contacts.update', 'contacts.delete', 'contacts.manage']
export const dueKeys = ['dues.view', 'dues.create', 'dues.update', 'dues.delete', 'dues.manage']
export const fileKeys = ['attachments.view', 'attachments.create', 'attachments.delete']
export const allKeys = [...contactKeys, ...dueKeys, ...fileKeys]

export const today = '2026-12-22'
export const egp = (amount: number): Money => ({ amount, currency: 'EGP' })
export const usd = (amount: number): Money => ({ amount, currency: 'USD' })

export const contact = (own: string, name: string, changes: Partial<Contact> = {}): Contact => ({
  id: own,
  name,
  phone: null,
  email: null,
  notes: null,
  is_client: false,
  is_vendor: false,
  is_employee: false,
  is_person: false,
  linked_user_id: null,
  is_archived: false,
  balance: { receivable: [], payable: [] },
  can: { update: true, delete: true },
  created_at: '2026-12-10T08:00:00Z',
  ...changes,
})

/** By name, as the API sorts them. The balances are worked out by ContactsApi. */
export const contacts: Contact[] = [
  contact(ids.ahmed, 'أحمد سمير', { is_person: true, phone: '(0100) 123-4567 / 0111 222 3333', email: 'ahmed@example.com', notes: 'زميل من العمل.\nيفضّل المكالمات مساءً.' }),
  contact(ids.delta, 'Delta Marketing', { is_client: true, is_vendor: true, email: 'accounts@delta.example' }),
  contact(ids.mona, 'منى عادل', { is_client: true }),
  contact(ids.old, 'Old Printer Co.', { is_vendor: true, is_archived: true }),
  contact(ids.sara, 'Sara Nabil', { is_employee: true, linked_user_id: shell.members[2]!.user!.id }),
]

export const due = (own: string, of: string, title: string, changes: Partial<Due> = {}): Due => {
  const amount = changes.amount ?? egp(50000)
  const settled = changes.settled ?? { ...amount, amount: 0 }
  const status = changes.status ?? 'open'
  return {
    id: own,
    contact: { id: of, name: contacts.find((item) => item.id === of)!.name },
    direction: 'receivable',
    kind: 'other',
    title,
    amount,
    settled,
    remaining: { ...amount, amount: status === 'cancelled' ? 0 : amount.amount - settled.amount },
    waiting: { ...amount, amount: 0 },
    due_on: null,
    status,
    is_overdue: false,
    origin: null,
    project_id: null,
    notes: null,
    attachments: [],
    can: { update: true, cancel: settled.amount === 0, delete: settled.amount === 0, settle: status === 'open' || status === 'partial' },
    created_at: '2026-12-12T08:00:00Z',
    ...changes,
  }
}

export const payment = (own: string, amount: Money, changes: Partial<DuePayment> = {}): DuePayment => ({
  id: own,
  amount,
  occurred_on: today,
  status: 'posted',
  is_hidden: false,
  transaction_id: ids.moved,
  created_by: { id: shell.ids.user, name: 'Omar Adel' },
  created_at: '2026-12-22T08:00:00Z',
  can: { remove: true },
  ...changes,
})
/** What the others see of one from somebody's private account. */
export const hidden = { is_hidden: true, transaction_id: null, created_by: null } satisfies Partial<DuePayment>

const nothing = { update: false, cancel: false, delete: false, settle: false }

/** The oldest first. */
export const dues: Due[] = [
  due(ids.settled, ids.ahmed, 'Taxi', { amount: egp(9000), settled: egp(9000), status: 'settled', due_on: '2026-12-01', payments: [payment(ids.taxiPaid, egp(9000), { ...hidden, occurred_on: '2026-12-02' })], can: { update: true, cancel: false, delete: false, settle: false } }),
  due(ids.forgiven, ids.ahmed, 'Lost book', { amount: egp(12000), status: 'cancelled' }),
  due(ids.dinner, ids.ahmed, 'Dinner on Thursday', { amount: egp(45050), notes: 'He pays on Sunday.' }),
  due(ids.kitchen, ids.mona, 'باقي حساب المطبخ', { amount: egp(1000000), settled: egp(250000), status: 'partial', due_on: '2026-12-18', is_overdue: true, payments: [payment(ids.firstPart, egp(250000), { occurred_on: '2026-12-14' })] }),
  due(ids.website, ids.delta, 'Website, second half', { amount: usd(90000), due_on: '2027-01-12' }),
  due(ids.invoice, ids.delta, 'Invoice 014', { amount: egp(1850000), kind: 'invoice', due_on: '2026-12-28', origin: { type: 'invoice', id: id(90) }, can: nothing }),
  due(ids.paper, ids.delta, 'Paper and ink', { direction: 'payable', kind: 'vendor_bill', amount: egp(220000), due_on: '2026-12-20', is_overdue: true }),
]

export const balance: ContactBalance = {
  contact_id: ids.delta,
  receivable: [egp(1850000), usd(90000)],
  payable: [egp(220000)],
  in_base: { receivable: egp(6350000), payable: egp(220000), net: egp(6130000), is_converted: true, unconverted_currencies: [] },
}
