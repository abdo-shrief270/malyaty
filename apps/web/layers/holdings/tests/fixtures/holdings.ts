import type { Money } from '~/types/api'
import type { Holding, HoldingPayout, HoldingValuation, MetalPrice, NetWorth, NetWorthPoint, OwedLine } from '#layers/holdings/app/types/holdings'
import { addHoldingMonths, goldWorth, holdingPayoutOf, isSavingsHolding } from '../../app/utils/holdings'
import { accounts, ids as accountIds } from '../../../accounts/tests/fixtures/accounts'

// Sample answers of /packages/contracts/openapi/holdings.yaml, checked against it by tests/contract.test.ts.

const id = (n: number): string => `01jhad${String(n).padStart(20, '0')}`
export const ids = { car: id(1), certificate: id(2), gold: id(3), necklace: id(4), bike: id(5), fridge: id(10), hany: id(11), ...{ bank: accountIds.bank, savings: accountIds.savings, card: accountIds.card, dollars: accountIds.dollars } }
export const holdingKeys = ['holdings.view', 'holdings.create', 'holdings.update', 'holdings.delete', 'holdings.manage']

export const today = '2026-12-22'
export const egp = (amount: number): Money => ({ amount, currency: 'EGP' })
export const everything = { update: true, delete: true, change_visibility: true }
export const nothing = { update: false, delete: false, change_visibility: false }

const metalPrice = (metal: 'gold' | 'silver', karat: number, amount: number): MetalPrice => ({ metal, karat, price_per_gram: egp(amount), price_on: today, source: 'feed', worth: null })
export const prices: MetalPrice[] = [metalPrice('gold', 18, 531_429), metalPrice('gold', 21, 620_000), metalPrice('gold', 22, 649_524), metalPrice('gold', 24, 708_571), metalPrice('silver', 24, 8_500)]
export const unknownPrices = (): MetalPrice[] => prices.map((price) => ({ ...price, price_per_gram: null, price_on: null, source: null }))

export const valuation = (n: number, day: string, amount: number): HoldingValuation => ({ id: id(n), valued_on: day, amount: egp(amount), created_at: `${day}T08:00:00Z` })
/** The latest day first. */
export const carValuations: HoldingValuation[] = [valuation(20, '2026-10-10', 38_000_000), valuation(21, '2026-04-02', 40_000_000), valuation(22, '2025-10-20', 42_000_000)]

/** What the API works out of the rest. */
export function holdingOf(fields: Partial<Omit<Holding, 'payout'>> & Pick<Holding, 'id' | 'type' | 'name'> & { payout?: Partial<HoldingPayout> | null; valued?: HoldingValuation }, known: MetalPrice[] = prices): Holding {
  const { valued, payout: pays, ...rest } = fields
  const currency = fields.currency ?? 'EGP'
  const made: Holding = {
    visibility: 'workspace', currency, grams: null, karat: null, purchase_amount: null, purchased_on: null, return_rate: null, matures_on: null,
    is_zakatable: fields.type === 'gold' || isSavingsHolding(fields.type), is_archived: false, ended_on: null, can: everything, created_at: '2026-10-10T08:00:00Z',
    ...rest,
    worth: { amount: null, base: null, basis: 'purchase', on: rest.purchased_on ?? null, price_per_gram: null }, payout: null,
  }
  if (fields.type === 'gold') {
    const price = known.find((item) => item.metal === 'gold' && item.karat === made.karat)
    const amount = price?.price_per_gram ? goldWorth(made.grams!, price.price_per_gram) : null
    made.worth = { amount, base: amount, basis: 'price', on: price?.price_on ?? null, price_per_gram: price?.price_per_gram ?? null }
  } else {
    const amount = valued?.amount ?? fields.worth?.amount ?? made.purchase_amount ?? { amount: 0, currency }
    made.worth = { ...made.worth, amount, base: currency === 'EGP' ? amount : null, basis: valued || fields.worth?.basis === 'estimate' ? 'estimate' : 'purchase', on: valued?.valued_on ?? fields.worth?.on ?? made.purchased_on }
  }
  if (pays?.frequency) {
    const typed = pays.is_typed ? pays.amount! : null
    const amount = typed ?? (made.return_rate && made.purchase_amount ? holdingPayoutOf({ put: made.purchase_amount, rate: made.return_rate, frequency: pays.frequency, first: made.purchased_on ?? '', last: made.matures_on ?? '' }) : null)
    const next = made.matures_on ?? (made.purchased_on ? addHoldingMonths(made.purchased_on, 12) : null)
    const isWhole = !!amount && !!pays.account && !!next
    const isEnded = made.is_archived || (!!made.matures_on && made.matures_on < today)
    const isShown = made.visibility === 'private' && accounts.find((account) => account.id === pays.account?.id)?.visibility === 'workspace'
    const status = isEnded ? 'ended' : !isWhole || isShown ? 'incomplete' : pays.status === 'incomplete' || !pays.status ? 'not_planned' : pays.status
    made.payout = { frequency: pays.frequency, amount, is_typed: !!typed, next_on: isEnded ? null : pays.next_on === undefined ? next : pays.next_on, account: pays.account ?? null, status, scheduled_item_id: status === 'planned' ? id(40) : null }
  }
  return made
}

const bank = accounts.find((account) => account.id === ids.bank)!
export const car = holdingOf({ id: ids.car, type: 'vehicle', name: 'Car', purchase_amount: egp(45_000_000), purchased_on: '2024-06-01', valued: carValuations[0] })
export const certificate = holdingOf({
  id: ids.certificate, type: 'certificate', name: 'Savings certificate', purchase_amount: egp(30_000_000), purchased_on: '2025-03-01', return_rate: '18', matures_on: '2028-03-01',
  payout: { frequency: 'monthly', next_on: '2027-01-01', account: { id: bank.id, name: bank.name }, status: 'planned' },
})
export const gold = holdingOf({ id: ids.gold, type: 'gold', name: 'Gold', grams: '40', karat: 21, purchase_amount: egp(20_000_000), purchased_on: '2025-01-15' })
export const bike = holdingOf({ id: ids.bike, type: 'other', name: 'Bike', purchase_amount: egp(900_000), is_archived: true, ended_on: '2026-08-01' })
export const holdings: Holding[] = [bike, car, gold, certificate]

const owedLine = (fields: Partial<OwedLine> & Pick<OwedLine, 'kind' | 'amount'>): OwedLine => ({ id: null, name: null, person: null, account_type: null, due_on: null, payments_left: null, count: 1, ...fields })
export const owes: OwedLine[] = [
  owedLine({ kind: 'scheduled', id: ids.fridge, name: 'Fridge in instalments', person: 'The corner shop', payments_left: 9, due_on: '2027-01-05', amount: egp(1_800_000) }),
  owedLine({ kind: 'account', id: ids.card, name: 'Credit card', account_type: 'credit_card', due_on: '2027-01-25', amount: egp(840_000) }),
  owedLine({ kind: 'due', id: ids.hany, name: 'Loan from Hany', person: 'Hany', due_on: '2027-03-01', amount: egp(500_000) }),
]
export const owedToMore = owedLine({ kind: 'more', count: 3, amount: egp(30_000) })
export const owedToModule = owedLine({ kind: 'instalments', id: ids.fridge, name: 'Phone in parts', payments_left: 2, amount: egp(40_000) })

/** Thirteen points, the first one a year ago. */
export const points: NetWorthPoint[] = [911_650, 908_000, 915_000, 913_000, 919_000, 922_000, 918_000, 926_000, 931_000, 929_000, 936_000, 939_000, 942_850].map((pounds, index) => {
  const debts = 3_140_000 + (12 - index) * 50_000
  return { on: addHoldingMonths('2025-12-22', index), net: egp(pounds * 100), assets: egp(pounds * 100 + debts), liabilities: egp(debts) }
})

export const inAccounts = 4_625_000
/** What GET /net-worth makes of the holdings there are. */
export function netWorthOf(all: Holding[], debts: OwedLine[] = owes): NetWorth {
  const kept = all.filter((holding) => !holding.is_archived)
  const counted = kept.filter((holding) => holding.worth.base)
  const sum = (amounts: Money[]): number => amounts.reduce((total, { amount }) => total + amount, 0)
  const types = [...new Set(counted.map((holding) => holding.type))]
  const owns: NetWorth['owns'] = [
    ...types.map((type) => {
      const of = counted.filter((holding) => holding.type === type)
      return { kind: type, count: of.length, amount: egp(sum(of.map((holding) => holding.worth.base!))), holding: of.length === 1 ? of[0]! : null }
    }),
    { kind: 'accounts' as const, count: 4, amount: egp(inAccounts), holding: null },
  ].sort((a, b) => b.amount.amount - a.amount.amount)
  const [assets, liabilities] = [sum(owns.map((line) => line.amount)), sum(debts.map((line) => line.amount))]
  return {
    on: today, net: egp(assets - liabilities), assets: egp(assets), liabilities: egp(liabilities), change: { amount: egp(assets - liabilities - 91_165_000), since: '2025-12-22' }, owns, owes: debts,
    missing_currencies: [...new Set(kept.filter((holding) => holding.worth.amount && !holding.worth.base).map((holding) => holding.currency))],
    without_price: kept.filter((holding) => !holding.worth.amount).map(({ id: own, name }) => ({ id: own, name })), leaves_out: [],
  }
}
