import { describe, expect, it } from 'vitest'
import { evenPart, isPlanKind, planFieldsOf, planSchedule, planTerms, readDecimalPercent, withWholePrice } from '../app/utils/schedule-plan'
import { kindsOf, mayConfirmAhead } from '../app/utils/scheduled'
import * as data from './fixtures/scheduled'

const fridge = data.plans[1]!
const fields = { ...planFieldsOf(fridge), amount: fridge.amount.amount }
const monthly = { frequency: 'monthly', interval: 1 } as const

it('knows what is paid in parts', () => {
  expect(['loan', 'installment', 'card_installment', 'gameya'].every((kind) => isPlanKind(kind as 'loan'))).toBe(true)
  expect(kindsOf(null).some(isPlanKind)).toBe(false)
})

it('divides as the API does, without a float', () => {
  expect(evenPart(100_000, 3)).toBe(33_333)
  expect(evenPart(9_007_199_254_740_991, 10)).toBe(900_719_925_474_099)
})

describe('a percentage', () => {
  it.each([['18.5', '18.5'], ['18.50', '18.5'], ['٢٢٫٧٥٪', '22.75'], ['0', '0'], ['5%', '5'], ['0.1234', '0.1234']])('%s is %s', (typed, sent) => expect(readDecimalPercent(typed, 4)).toBe(sent))
  it.each(['', '-1', '1000', '1.23456', 'x'])('%s is none', (typed) => expect(readDecimalPercent(typed, 4)).toBeNull())
  it('has as many decimals as the field takes', () => expect(readDecimalPercent('1.234', 2)).toBeNull())
})

describe('the terms', () => {
  it('have a fee only on a card, and only with the first payment', () => {
    expect(planTerms('installment', { ...fields, fee: 5 }, 'EGP')).toEqual({ amount: data.egp(200_000), paid_before: 3 })
    expect(planTerms('card_installment', { ...fields, fee: 5 }, 'EGP').fee).toBeNull()
    expect(planTerms('card_installment', { ...fields, before: 0, fee: 5 }, 'EGP').fee).toEqual(data.egp(5))
  })
  it('keep the schedule as it is when nothing of it changed, also one that ends on a day', () => {
    const own = { ...fridge, schedule: { ...fridge.schedule, total_occurrences: null, ends_on: '2027-09-30' } }
    expect(planSchedule(own, fields, monthly, '2027-01-15')).toMatchObject({ ends_on: '2027-09-30', total_occurrences: null })
    expect(planSchedule(own, { ...fields, count: 10 }, monthly, '2027-01-15')).toMatchObject({ ends_on: null, total_occurrences: 7 })
  })
})

it('gives the last payment what the others leave over', () => {
  const payment = (number: number) => ({ number, due_on: '2027-01-01', direction: 'outflow' as const, amount: data.egp(33_333), principal: data.egp(33_333), interest: null })
  const preview = { days: [], count: 3, last_on: null, plan: { amount: data.egp(33_333), total: data.egp(99_999), total_interest: data.egp(0), payout: null, payments: [payment(1), payment(2), payment(3)] } }
  const { plan } = withWholePrice(preview, 100_000, 3)
  expect(plan!.total).toEqual(data.egp(100_000))
  expect(plan!.payments.map(({ amount }) => amount.amount)).toEqual([33_333, 33_333, 33_334])
  expect(withWholePrice(preview, 99_999, 3)).toBe(preview)
})

it('lets everything of the next day be paid ahead, and nothing after it', () => {
  const [, carLater, next, turn] = data.planOccurrences
  expect([next!, turn!].map((one) => mayConfirmAhead([next!, turn!], one))).toEqual([true, true])
  expect(mayConfirmAhead([data.planOccurrences[0]!, carLater!], carLater!)).toBe(false)
})
