import type { DebtMethod, DebtPlan, PlannedDebt } from '#layers/planning/app/types/debts'
import { ids as cardIds } from '../../../credit_cards/tests/fixtures/cards'
import { egp, ids as scheduledIds } from '../../../scheduled/tests/fixtures/scheduled'

// Sample answers of `GET /debt-plan`, checked against /packages/contracts/openapi/planning.yaml by tests/debts.contract.test.ts. The sums are those of the API for the
// debts of the agreed screen: 8,400 on a card at 3% a month with at least 400, 5,000 owed to Hany until May, and nine payments of 2,000 for a fridge.

export const today = '2027-01-12'
const debt = (type: PlannedDebt['record']['type'], id: string, changes: Partial<PlannedDebt> & Pick<PlannedDebt, 'kind' | 'name' | 'left'>): PlannedDebt => ({ record: { type, id }, contact_name: null, rate: null, ends_on: null, problem: null, ...changes })

export const ids = { card: cardIds.gold, fridge: scheduledIds.fridge, hany: '01jdue00000000000000000070', lunch: '01jdue00000000000000000071' }
export const card = debt('credit_card', ids.card, { kind: 'card', name: 'Card', left: egp(840_000), rate: { percent: '3', per: 'month', method: null }, ends_on: '2027-05' })
export const hany = debt('due', ids.hany, { kind: 'borrowed', name: 'Money borrowed', contact_name: 'Hany', left: egp(500_000), ends_on: '2027-05' })
export const fridge = debt('scheduled_item', ids.fridge, { kind: 'installment', name: 'Fridge', left: egp(1_800_000), ends_on: '2027-07' })

export const empty: DebtPlan = { method: 'avalanche', extra: egp(0), starts_on: '2027-01', ends_on: null, owed: egp(0), interest: egp(0), interest_of_least: egp(0), kept: egp(0), first: null, debts: [], without_rate: [], leaves_out: [] }

/** What the API answers for one method and some extra money: nothing extra, and what the screen has. */
export function planOf(method: DebtMethod, extra: number): DebtPlan {
  const isSmallest = method === 'snowball'
  const ends = extra ? { card: '2027-05', hany: isSmallest ? '2027-03' : '2027-05', fridge: '2027-07' } : { card: '2028-06', hany: '2027-05', fridge: '2027-09' }
  const debts = [{ ...card, ends_on: ends.card }, { ...hany, ends_on: ends.hany }, { ...fridge, ends_on: ends.fridge }]
  const interest = extra ? (isSmallest ? 97_800 : 74_600) : 290_000
  return {
    ...empty,
    method,
    extra: egp(extra),
    ends_on: Object.values(ends).sort().at(-1)!,
    owed: egp(3_140_000),
    interest: egp(interest),
    interest_of_least: egp(493_700),
    kept: egp(493_700 - interest),
    first: { record: (isSmallest ? hany : card).record, reason: isSmallest ? 'smallest' : 'most_expensive' },
    debts: isSmallest ? [debts[1]!, debts[0]!, debts[2]!] : debts,
  }
}
