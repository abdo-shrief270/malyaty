import type { Money } from '~/types/api'
import type { ForecastGroup, ForecastMovement, ForecastSettings } from '#layers/forecast/app/types/forecast'
import type { CalendarEntry, CalendarFeed } from '#layers/calendar/app/types/calendar'
import type { Scenario } from '#layers/planning/app/types/planning'
import { ids as accountIds } from '../../../accounts/tests/fixtures/accounts'

// One person's money from 12 January 2027 on, for the tests of the layers forecast, planning and calendar. The answers of
// the API are worked out from it (support/planned-api.ts) and checked against the contracts by tests/contract.test.ts.

const id = (kind: string, n: number): string => `01j${kind}${String(n).padStart(20, '0')}`

export const today = '2027-01-12'
export const egp = (amount: number): Money => ({ amount: amount * 100, currency: 'EGP' })
export const ids = {
  electricity: id('sch', 31), rent: id('sch', 32), gameya: id('sch', 33), salary: id('sch', 34), school: id('sch', 35), fuel: id('txn', 41), certificate: id('txn', 42), noor: id('due', 43),
  card: accountIds.card, loan: id('sch', 36), phone: id('sce', 51), flat: id('sce', 52), feed: id('fee', 61),
}
export const plannedKeys = ['forecast.view', 'forecast.manage', 'planning.view', 'planning.create', 'planning.update', 'planning.delete', 'calendar.view', 'calendar.create', 'calendar.update', 'scheduled.view', 'scheduled.create', 'dues.view']

export const inAccounts = egp(46_250)

const last = (year: number, month: number): number => new Date(Date.UTC(year, month, 0)).getUTCDate()
/** That day of the month, `after` months after January 2027. */
export const dayOf = (day: number, after = 0): string => {
  const first = new Date(Date.UTC(2027, after, 1))
  return new Date(Date.UTC(2027, after, Math.min(day, last(first.getUTCFullYear(), first.getUTCMonth() + 1)))).toISOString().slice(0, 10)
}

const movement = (group: ForecastGroup, kind: string, title: string | null, on: string, amount: number, record: [string, string], changes: Partial<ForecastMovement> = {}): ForecastMovement => ({
  on,
  planned_on: on,
  direction: amount > 0 ? 'in' : 'out',
  amount: egp(Math.abs(amount)),
  worth: egp(Math.abs(amount)),
  group,
  kind,
  title,
  contact: null,
  account_id: accountIds.bank,
  record: { type: record[0], id: record[1] },
  scheduled_item_id: null,
  is_estimate: false,
  counts: true,
  ...changes,
})
const repeating = (group: ForecastGroup, kind: string, title: string, item: string, day: number, amount: number, more: Partial<ForecastMovement> = {}): ForecastMovement[] =>
  Array.from({ length: 13 }, (_, after) => movement(group, kind, title, dayOf(day, after), amount, ['scheduled_occurrence', `${item.slice(0, 20)}${String(after).padStart(6, '0')}`], { scheduled_item_id: item, ...more }))

/** What is planned, for a year and a little more. */
export const movements: ForecastMovement[] = [
  ...repeating('bills', 'variable_bill', 'Electricity and internet', ids.electricity, 15, -1350, { is_estimate: true }),
  ...repeating('bills', 'recurring_expense', 'Rent', ids.rent, 20, -9000),
  movement('card', 'card_statement', 'Nile Bank card', dayOf(25), -6900, ['credit_card', ids.card], { account_id: null }),
  // Later statements are not closed yet.
  ...Array.from({ length: 12 }, (_, after) => movement('card', 'card_statement', 'Nile Bank card', dayOf(25, after + 1), -6000, ['credit_card', ids.card], { account_id: null, is_estimate: true })),
  ...repeating('gameya', 'gameya', "Gam'eya", ids.gameya, 26, -2000),
  ...repeating('income', 'salary', 'Salary', ids.salary, 28, 22_000),
  movement('bills', 'recurring_expense', 'School', dayOf(10, 2), -18_000, ['scheduled_occurrence', ids.school], { scheduled_item_id: ids.school }),
].sort((a, b) => a.on.localeCompare(b.on))

const recorded = (title: string | null, on: string, amount: number, own: string): CalendarEntry => ({ ...movement('bills', amount > 0 ? 'income' : 'expense', title, on, amount, ['transaction', own]), group: null, worth: null, counts: false, is_done: true })
export const recordedEntries: CalendarEntry[] = [recorded('Certificate', dayOf(5), 4500, ids.certificate), recorded('Fuel', dayOf(10), -630, ids.fuel)]
/** An instalment that is paid to somebody, and not with a card. */
export const sofa = movement('loans', 'installment', 'Sofa', dayOf(16), -500, ['scheduled_occurrence', `${ids.loan.slice(0, 20)}000099`], { scheduled_item_id: ids.loan })
/** A salary whose day has come, which waits as a transaction. */
export const salaryWaits = movement('income', 'salary', 'Salary', today, 22_000, ['transaction', id('txn', 45)], { scheduled_item_id: ids.salary })
/** A due somebody pays, which is no income that repeats. */
export const noorPays = movement('dues', 'invoice', null, dayOf(14), 20_000, ['due', ids.noor], { contact: { id: '01jcon00000000000000000044', name: 'Al Noor' }, account_id: null })

export const settings: ForecastSettings = { card_payment: 'full', with_goals: false, can: { update: true } }

const mine = { update: true, delete: true }
export const scenarios: Scenario[] = [
  { id: ids.phone, name: 'Buy a phone for 15,000 in March', adjustments: [{ type: 'purchase', title: 'a phone', on: '2027-03-02', amount: egp(15_000) }], items: [], outcome: null, can: mine, created_at: '2027-01-10T08:00:00Z' },
  { id: ids.flat, name: 'Move to a flat for 11,000', adjustments: [{ type: 'change_item', item_id: ids.rent, from: '2027-02', amount: egp(11_000) }], items: [{ id: ids.rent, title: 'Rent' }], outcome: null, can: mine, created_at: '2027-01-09T08:00:00Z' },
]

export const feed = (changes: Partial<CalendarFeed> = {}): CalendarFeed => ({ id: ids.feed, name: 'Phone', include: ['in', 'out', 'dues'], shows_amounts: false, can: mine, created_at: '2027-01-02T08:00:00Z', ...changes })
