import { describe, expect, it } from 'vitest'
import { addHoldingMonths, goldWorth, groupOfHolding, holdingIcon, holdingPayoutOf, isHoldingType, readGrams, readReturnRate } from '../app/utils/holdings'
import { nearestWorthPoint, worthChartShape, worthTickScale } from '../app/utils/worth-chart'
import { egp, points } from './fixtures/holdings'

describe('what is typed', () => {
  it.each([['12.5', '12.5'], ['١٢٫٥', '12.5'], ['40', '40'], ['0.2500', '0.25'], ['0', null], ['', null], ['-3', null], ['1.23456', null], ['12345678', null], ['two', null]])('%s grams are %s', (typed, read) => expect(readGrams(typed)).toBe(read))
  it.each([['18', '18'], ['17.50', '17.5'], ['0', '0'], ['1234', null], ['x', null]])('a rate of %s is %s', (typed, read) => expect(readReturnRate(typed)).toBe(read))
})

describe('what comes out', () => {
  it('gold is grams by the price of a gram, rounded half up', () => {
    expect(goldWorth('12.5', egp(620_000))).toEqual(egp(7_750_000))
    expect(goldWorth('0.0001', egp(5_000))).toEqual(egp(1))
    expect(goldWorth('9999999.9999', egp(999_999_999_999))).toBeNull()
  })
  it.each([
    ['monthly', 450_000], ['quarterly', 1_350_000], ['yearly', 5_400_000], ['at_end', 16_200_000],
  ] as const)('300,000 at 18%% pays %s', (frequency, amount) => {
    expect(holdingPayoutOf({ put: egp(30_000_000), rate: '18', frequency, first: '2025-03-01', last: '2028-03-01' })).toEqual(egp(amount))
  })
  it('counts days when it is not whole months, and says nothing without a term', () => {
    expect(holdingPayoutOf({ put: egp(36_500_000), rate: '10', frequency: 'at_end', first: '2026-01-01', last: '2026-01-11' })).toEqual(egp(100_000))
    expect(holdingPayoutOf({ put: egp(100), rate: '10', frequency: 'at_end', first: '', last: '2026-01-11' })).toBeNull()
  })
  it('a month on from the last day of a longer one', () => expect([addHoldingMonths('2026-01-31', 1), addHoldingMonths('2026-12-22', 2)]).toEqual(['2026-02-28', '2027-02-22']))
  it('knows its kinds', () => {
    expect([groupOfHolding('deposit'), groupOfHolding('equipment'), isHoldingType('gold'), isHoldingType('moon'), holdingIcon('accounts'), holdingIcon('new')]).toEqual(['savings', 'else', true, false, 'wallet', 'package'])
  })
})

describe('the line', () => {
  const worth = points.map(({ on, net }) => ({ on, amount: net.amount }))
  it('goes from one edge to the other with round numbers beside it', () => {
    const shape = worthChartShape(worth, 100)
    expect([shape.places[0]!.x, shape.places.at(-1)!.x]).toEqual([0, 100])
    expect(shape.ticks.length).toBeGreaterThan(1)
    for (const { value } of shape.ticks) expect(value % 10_000).toBe(0)
    for (const { y } of [...shape.places, ...shape.ticks]) expect(y >= 0 && y <= 100).toBe(true)
  })
  it('stands when nothing changed, at zero and below it', () => {
    for (const amounts of [[0, 0], [500, 500], [-900, 300]]) {
      const shape = worthChartShape(amounts.map((amount, index) => ({ on: `2026-0${index + 1}-01`, amount })), 100)
      for (const { x, y } of shape.places) expect(Number.isFinite(x) && Number.isFinite(y)).toBe(true)
    }
  })
  it('names its unit by its size', () => {
    expect(worthTickScale([{ y: 0, value: 900 }]).name).toBe('whole')
    expect(worthTickScale([{ y: 0, value: 940_000 }, { y: 1, value: 920_000 }]).name).toBe('thousands')
    expect(worthTickScale([{ y: 0, value: 4_000_000 }, { y: 1, value: 2_000_000 }]).name).toBe('millions')
  })
  it('finds the point under the pointer', () => expect(nearestWorthPoint(worthChartShape(worth, 100).places, 51)).toBe(6))
})
