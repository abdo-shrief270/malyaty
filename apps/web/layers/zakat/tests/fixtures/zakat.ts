import type { HijriDate, ZakatCalculation, ZakatChoice, ZakatChoiceType, ZakatEstimate, ZakatGroup, ZakatPayment, ZakatProfile } from '#layers/zakat/app/types/zakat'
import { ids as accountIds } from '../../../accounts/tests/fixtures/accounts'
import { egp, ids as holdingIds } from '../../../holdings/tests/fixtures/holdings'

// Sample answers of /packages/contracts/openapi/zakat.yaml, checked against it by tests/contract.test.ts.

const id = (n: number): string => `01jzak${String(n).padStart(20, '0')}`
export const ids = { last: id(1), now: id(2), payment: id(10), spent: id(20), owedToUs: id(30), hany: id(31), phone: id(32), lent: id(33), ...{ bank: accountIds.bank, savings: accountIds.savings, card: accountIds.card, gold: holdingIds.gold, certificate: holdingIds.certificate, car: holdingIds.car } }
export const zakatKeys = ['zakat.view', 'zakat.create']
export { egp }

const hijri = (year: number, month: number, day: number, text: string): HijriDate => ({ year, month, day, text })
export const ramadan = { on: '2027-02-08', hijri: hijri(1448, 9, 1, '1 Ramadan 1448') }
export const ramadanBefore = { on: '2026-02-18', hijri: hijri(1447, 9, 1, '1 Ramadan 1447') }

const item = (type: ZakatChoiceType, own: string, name: string, amount: number, more: Partial<NonNullable<ZakatGroup['items']>[number]> = {}) => ({ type, id: own, name, person: null, due_on: null, grams: null, karat: null, amount: egp(amount), ...more })
export const counted: ZakatGroup[] = [
  { kind: 'accounts', count: 2, amount: egp(4_625_000), items: [item('account', ids.bank, 'Salary', 4_500_000), item('account', ids.savings, 'Savings', 125_000)] },
  { kind: 'gold', count: 1, amount: egp(24_800_000), items: [item('holding', ids.gold, 'Gold', 24_800_000, { grams: '40', karat: 21 })] },
  { kind: 'certificate', count: 1, amount: egp(30_000_000), items: [item('holding', ids.certificate, 'Savings certificate', 30_000_000)] },
  { kind: 'receivables', count: 2, amount: egp(390_000), items: [item('scheduled_item', ids.lent, 'Loan to Omar', 300_000, { person: 'Omar', due_on: '2027-01-01' }), item('due', ids.owedToUs, 'Lunch', 90_000, { person: 'Mona' })] },
]
export const deducted: ZakatGroup[] = [
  { kind: 'owed_accounts', count: 1, amount: egp(840_000), items: [item('account', ids.card, 'Credit card', 840_000)] },
  { kind: 'payables', count: 2, amount: egp(500_000), items: [item('due', ids.hany, 'Loan from Hany', 380_000, { person: 'Hany', due_on: '2027-03-01' }), item('scheduled_item', ids.phone, 'Phone in parts', 120_000, { due_on: '2026-12-20' })] },
]

const nisab = { basis: 'gold' as const, grams: 85, karat: 21, price_per_gram: egp(620_000), price_on: '2026-12-22', amount: egp(52_700_000) }
export const estimate = (changes: Partial<ZakatEstimate> = {}): ZakatEstimate => ({
  is_estimate: true, has_profile: true, calculated_on: '2026-12-22', counted, deducted, zakatable: egp(58_475_000), nisab, is_due: true, rate_percent: '2.5', due: egp(1_461_875), calendar: 'hijri',
  due_on: ramadan.on, due_on_hijri: ramadan.hijri, calculation: null, missing_currencies: [], without_price: [], ...changes,
})
/** Nobody knows the price of gold. */
export const withoutNisab = { nisab: null, is_due: null, due: null, counted: counted.filter((group) => group.kind !== 'gold'), zakatable: egp(33_675_000), without_price: [{ id: ids.gold, name: 'Gold' }] }

export const payment = (own: string, amount: number, day: string, changes: Partial<ZakatPayment> = {}): ZakatPayment => ({ id: own, amount: egp(amount), base: egp(amount), paid_on: day, counts: true, account: { id: ids.bank, name: 'Salary' }, transaction_id: ids.spent, ...changes })
export const bare = (groups: ZakatGroup[]): ZakatGroup[] => groups.map(({ kind, count, amount }) => ({ kind, count, amount }))

/** What the API works out of what is paid. */
export function calculation(fields: Partial<ZakatCalculation> & Pick<ZakatCalculation, 'id' | 'due'>): ZakatCalculation {
  const payments = fields.payments ?? []
  const sum = (counts: boolean): number => payments.filter((item) => item.counts === counts).reduce((total, item) => total + item.base.amount, 0)
  const left = Math.max(0, fields.due.amount - sum(true))
  return {
    is_estimate: true, calculated_on: '2026-12-22', due_on: ramadan.on, calendar: 'hijri', due_on_hijri: ramadan.hijri, nisab_basis: 'gold', nisab: nisab.amount, zakatable: egp(58_475_000), counted: bare(counted), deducted: bare(deducted),
    created_at: '2026-12-22T09:00:00Z', ...fields, payments, paid: egp(sum(true)), waiting: egp(sum(false)), left: egp(left), is_paid: fields.due.amount > 0 && left === 0,
  }
}
export const lastYear = calculation({ id: ids.last, due: egp(1_290_000), zakatable: egp(51_600_000), calculated_on: '2026-02-18', due_on: ramadanBefore.on, due_on_hijri: ramadanBefore.hijri, created_at: '2026-02-18T09:00:00Z', payments: [payment(ids.payment, 1_290_000, '2026-02-20')] })

const choice = (type: ZakatChoice['type'], own: string, name: string, kind: string, amount: number | null, counts: boolean, isDeducted = false): ZakatChoice => ({ type, id: own, name, kind, amount: amount === null ? null : egp(amount), is_deducted: isDeducted, counts, by_default: counts })
export const choices: ZakatChoice[] = [
  choice('account', ids.bank, 'Salary', 'bank', 4_500_000, true),
  choice('account', ids.savings, 'Savings', 'bank', 125_000, true),
  choice('account', ids.card, 'Credit card', 'credit_card', 840_000, true, true),
  choice('holding', ids.gold, 'Gold', 'gold', 24_800_000, true),
  choice('holding', ids.certificate, 'Savings certificate', 'certificate', 30_000_000, true),
  choice('holding', ids.car, 'Car', 'vehicle', 38_000_000, false),
  choice('due', ids.owedToUs, 'Lunch', 'receivable', 90_000, true),
  choice('due', ids.hany, 'Loan from Hany', 'payable', 380_000, true, true),
  choice('scheduled_item', ids.lent, 'Loan to Omar', 'loan', 300_000, true),
  choice('scheduled_item', ids.phone, 'Phone in parts', 'installment', 120_000, true, true),
]
export const profile: ZakatProfile = { is_saved: true, nisab_basis: 'gold', calendar: 'hijri', hawl_starts_on: ramadanBefore.on, hawl_starts_on_hijri: ramadanBefore.hijri, choices }
/** Before anything was said. */
export const noProfile: ZakatProfile = { ...profile, is_saved: false, hawl_starts_on: null, hawl_starts_on_hijri: null }
