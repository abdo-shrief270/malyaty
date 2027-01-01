import type { Money } from '~/types/api'
import type { ScheduledItem, ScheduledOccurrence, SchedulePlan } from '#layers/scheduled/app/types/scheduled'
import { ids as accountIds } from '../../../accounts/tests/fixtures/accounts'

// Sample answers of /packages/contracts/openapi/scheduled.yaml, checked against it by tests/contract.test.ts.

const id = (n: number): string => `01jsch${String(n).padStart(20, '0')}`

export const ids = { rent: id(1), internet: id(2), power: id(3), salary: id(4), gym: id(5), rentLate: id(20), rentNext: id(21), rentLater: id(22), powerToday: id(23), rentPaid: id(24), rentSkipped: id(25), salaryNext: id(26), moved: id(60), car: id(7), fridge: id(8), circle: id(9), carNext: id(30), carLater: id(31), circleTurn: id(32), circleNext: id(33) }
export const scheduledKeys = ['scheduled.view', 'scheduled.create', 'scheduled.update', 'scheduled.delete']

export const today = '2026-12-22'
export const egp = (amount: number): Money => ({ amount, currency: 'EGP' })
const everything = { update: true, pause: true, resume: false, settle_early: false, delete: true }

export const item = (own: string, title: string, changes: Partial<ScheduledItem> = {}): ScheduledItem => ({
  id: own,
  kind: 'recurring_expense',
  direction: 'outflow',
  title,
  amount: egp(800_000),
  amount_is_estimate: false,
  plan: null,
  account: { id: accountIds.bank, name: 'Salary', type: 'bank' },
  category: null,
  contact: null,
  schedule: { frequency: 'monthly', interval: 1, starts_on: '2026-10-01', ends_on: null, total_occurrences: null, last_on: null, continues_on: '2027-01-01' },
  next_on: '2026-12-01',
  posting_mode: 'confirm',
  status: 'active',
  visibility: 'workspace',
  can: everything,
  created_at: '2026-10-01T08:00:00Z',
  ...changes,
})

export const items: ScheduledItem[] = [
  item(ids.rent, 'Rent'),
  item(ids.power, 'Electricity', { kind: 'variable_bill', amount: egp(60_000), amount_is_estimate: true, next_on: today, schedule: { ...item('', '').schedule, starts_on: '2026-11-22', continues_on: today } }),
  item(ids.internet, 'Internet', { kind: 'subscription', amount: egp(45_000), posting_mode: 'auto', next_on: '2027-01-05', schedule: { ...item('', '').schedule, frequency: 'custom', interval: 30, starts_on: '2027-01-05', total_occurrences: 12, last_on: '2027-12-01', continues_on: '2027-01-05' } }),
  item(ids.gym, 'Gym', { status: 'paused', can: { ...everything, pause: false, resume: true }, visibility: 'private', account: { id: accountIds.savings, name: 'Savings', type: 'bank' } }),
  item(ids.salary, 'Salary', { kind: 'salary', direction: 'inflow', amount: egp(2_500_000), posting_mode: 'auto', next_on: '2026-12-27', schedule: { ...item('', '').schedule, starts_on: '2026-10-27', continues_on: '2026-12-27' } }),
]

const plan = (count: number, paid: number, total: number, left: number, changes: Partial<SchedulePlan> = {}): SchedulePlan => ({ count, paid, paid_before: paid, total: egp(total), left: egp(left), to_settle: changes.gameya ? null : egp(left), is_fixed: false, loan: null, fee: null, gameya: null, ...changes })
const times = (starts: string, count: number, last: string) => ({ frequency: 'monthly' as const, interval: 1, starts_on: starts, ends_on: null, total_occurrences: count, last_on: last, continues_on: starts })
const settles = { ...everything, settle_early: true }

/** What is paid in parts: a loan whose terms are fixed, a fridge of which nothing was recorded yet, and a gam'eya. */
export const plans: ScheduledItem[] = [
  item(ids.car, 'Car loan', { kind: 'loan', amount: egp(460_000), plan: plan(24, 10, 10_000_000, 5_833_350, { is_fixed: true, loan: { principal: egp(10_000_000), annual_rate: '5.2', method: 'flat' } }), next_on: '2027-01-10', schedule: times('2026-03-10', 24, '2028-02-10'), can: settles }),
  item(ids.fridge, 'Fridge', { kind: 'installment', amount: egp(200_000), plan: plan(12, 3, 2_400_000, 1_800_000), next_on: '2027-01-15', schedule: times('2027-01-15', 9, '2027-09-15'), can: settles }),
  item(ids.circle, 'Family circle', { kind: 'gameya', amount: egp(100_000), plan: plan(10, 2, 1_000_000, 800_000, { gameya: { turn: 5, turn_on: '2027-03-01', payout: egp(1_000_000) } }), next_on: '2027-01-01', schedule: times('2027-01-01', 8, '2027-08-01') }),
]

export const occurrence = (own: string, of: string, dueOn: string, changes: Partial<ScheduledOccurrence> = {}): ScheduledOccurrence => {
  const { id: itemId, kind, direction, title, posting_mode, amount_is_estimate, account, amount } = [...items, ...plans].find((one) => one.id === of)!
  return {
    id: own,
    item: { id: itemId, kind, direction, title, posting_mode, amount_is_estimate, account },
    due_on: dueOn,
    direction,
    amount,
    principal: null,
    interest: null,
    status: dueOn < today ? 'overdue' : dueOn === today ? 'due' : 'upcoming',
    settled_early: false,
    problem: null,
    transaction: null,
    transaction_is_hidden: false,
    can: { confirm: true, skip: true, reopen: false },
    ...changes,
  }
}
export const occurrences: ScheduledOccurrence[] = [
  occurrence(ids.rentSkipped, ids.rent, '2026-10-01', { status: 'skipped', can: { confirm: false, skip: false, reopen: true } }),
  occurrence(ids.rentPaid, ids.rent, '2026-11-01', { status: 'posted', transaction: { id: ids.moved, status: 'posted', account_id: accountIds.bank, amount: egp(810_000), occurred_on: '2026-11-02' }, can: { confirm: false, skip: false, reopen: false } }),
  occurrence(ids.rentLate, ids.rent, '2026-12-01'),
  occurrence(ids.powerToday, ids.power, today),
  occurrence(ids.salaryNext, ids.salary, '2026-12-27'),
  occurrence(ids.rentNext, ids.rent, '2027-01-01'),
  occurrence(ids.rentLater, ids.rent, '2027-02-01'),
]

/** The next days of what is paid in parts. */
export const planOccurrences: ScheduledOccurrence[] = [
  occurrence(ids.carNext, ids.car, '2027-01-10', { principal: egp(416_666), interest: egp(43_334) }),
  occurrence(ids.carLater, ids.car, '2027-02-10', { principal: egp(416_666), interest: egp(43_334) }),
  occurrence(ids.circleNext, ids.circle, '2027-03-01', { principal: egp(100_000) }),
  occurrence(ids.circleTurn, ids.circle, '2027-03-01', { direction: 'inflow', amount: egp(1_000_000) }),
]
