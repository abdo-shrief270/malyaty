import type { Money } from '~/types/api'
import type { ScheduledItem } from '#layers/scheduled/app/types/scheduled'
import type { Card, CardReward, CardSettings, CardStatement, CardSuggestion } from '#layers/credit_cards/app/types/cards'
import { account, ids as accountIds } from '../../../accounts/tests/fixtures/accounts'
import { item } from '../../../scheduled/tests/fixtures/scheduled'

// Sample answers of /packages/contracts/openapi/credit_cards.yaml, checked against it by tests/contract.test.ts.

const id = (n: number): string => `01jcrd${String(n).padStart(20, '0')}`

export const ids = { gold: accountIds.card, old: accountIds.oldCard, silver: id(1), december: id(10), november: id(11), october: id(12), september: id(13), phone: id(20), done: id(21), cashback: id(30), gift: id(31), recorded: id(40) }
export const cardKeys = ['credit_cards.view', 'credit_cards.manage']
export const today = '2026-12-22'
export const egp = (amount: number): Money => ({ amount, currency: 'EGP' })

export const settings = (changes: Partial<CardSettings> = {}): CardSettings => ({
  limit: egp(5_000_000),
  statement_day: 15,
  due_day: 5,
  min_payment_percent: '5',
  monthly_interest_rate: '3.25',
  annual_fee: egp(60_000),
  annual_fee_month: 3,
  late_fee: egp(15_000),
  cash_advance_fee_percent: '3',
  reward_type: 'none',
  reward_rate: '0',
  ...changes,
})

/** Used 3,750.25, of which 3,000 are to pay, and 1,000 are kept for instalments. */
export const card = (changes: Partial<Card> = {}): Card => ({
  account: { id: ids.gold, name: 'Gold card', institution: 'CIB', last_four: '0077', currency: 'EGP', visibility: 'workspace', is_archived: false },
  settings: settings(),
  used: egp(375_025),
  kept: egp(900_000),
  available: egp(3_724_975),
  to_pay: { statement_id: ids.december, amount: egp(300_000), minimum: egp(15_000), due_on: '2027-01-05', days_left: 14 },
  overdue: null,
  open_period: { from: '2026-12-16', closes_on: '2027-01-15', spent: egp(75_025), estimated_cashback: null },
  can: { update: true, pay: true, buy: true, record_fee: true },
  ...changes,
})
export const gold = card()
export const silver = card({
  account: { ...gold.account, id: ids.silver, name: 'Silver card', institution: null, last_four: null },
  used: egp(20_000),
  kept: egp(0),
  available: egp(4_980_000),
  to_pay: null,
})
/** Of a card nobody has said anything about. */
export const bare = { settings: null, kept: egp(0), available: null, to_pay: null, overdue: null, open_period: null }
export const silverAccount = account({ id: ids.silver, type: 'credit_card', name: 'Silver card', amount: -20_000, include_in_safe_to_spend: false, sort: 9 })

const statement = (own: string, month: string, due: string, changes: Partial<CardStatement>): CardStatement => ({
  id: own,
  period_start_on: `${month}-01`,
  period_end_on: `${month}-15`,
  due_on: due,
  balance: egp(300_000),
  minimum: egp(15_000),
  paid: egp(0),
  left: egp(300_000),
  status: 'open',
  paid_on: null,
  ...changes,
})
export const statements: CardStatement[] = [
  statement(ids.december, '2026-12', '2027-01-05', {}),
  statement(ids.november, '2026-11', '2026-12-05', { balance: egp(525_000), minimum: egp(26_250), paid: egp(500_000), left: egp(25_000), status: 'partial' }),
  statement(ids.october, '2026-10', '2026-11-05', { balance: egp(710_000), minimum: egp(35_500), paid: egp(710_000), left: egp(0), status: 'paid', paid_on: '2026-11-04' }),
  statement(ids.september, '2026-09', '2026-10-05', { balance: egp(-5_000), minimum: egp(0), left: egp(0), status: 'paid' }),
]

export const suggestions: CardSuggestion[] = [
  { kind: 'interest', statement_id: ids.november, amount: egp(813) },
  { kind: 'annual_fee', statement_id: null, amount: egp(60_000) },
]

export const rewards: CardReward[] = [
  { id: ids.cashback, kind: 'cashback', value: 12_050, earned_on: '2026-12-15', note: 'November' },
  { id: ids.gift, kind: 'points', value: 3, earned_on: '2025-06-01', note: null },
]

const onCard = { account: { id: ids.gold, name: 'Gold card', type: 'credit_card' }, kind: 'card_installment' as const, posting_mode: 'auto' as const }
const plan = { paid_before: 0, is_fixed: true, loan: null, fee: null, gameya: null }
/** One that goes on and one that is paid off. */
export const instalments: ScheduledItem[] = [
  item(ids.phone, 'Phone', { ...onCard, amount: egp(100_000), plan: { ...plan, count: 12, paid: 3, total: egp(1_200_000), left: egp(900_000), to_settle: egp(900_000) }, next_on: '2027-01-15', schedule: { frequency: 'monthly', interval: 1, starts_on: '2026-10-15', ends_on: null, total_occurrences: 12, last_on: '2027-09-15', continues_on: '2027-01-15' } }),
  item(ids.done, 'Oven', { ...onCard, status: 'completed', amount: egp(50_000), plan: { ...plan, count: 6, paid: 6, total: egp(300_000), left: egp(0), to_settle: egp(0) }, next_on: null }),
]
