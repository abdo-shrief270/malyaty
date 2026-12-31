import { describe, expect, it } from 'vitest'
import { isSameRhythm, isWholeUpTo, kindsOf, rhythmKey, rhythmOf, startOf, usualRhythms } from '../app/utils/scheduled'
import * as data from './fixtures/scheduled'

describe('what a form about one day starts with', () => {
  const [, , late, today, next] = data.occurrences
  it('is the plan, on its own day', () => {
    expect(startOf(late!, data.today)).toEqual({ amount: data.egp(800_000), occurred_on: '2026-12-01', account_id: late!.item.account.id })
    expect(startOf(today!, data.today).occurred_on).toBe(data.today)
  })
  it('is today for a day that has not come', () => expect(startOf(next!, data.today).occurred_on).toBe(data.today))
  it('is what waits already', () => {
    const transaction = { id: data.ids.moved, status: 'pending', account_id: 'other', amount: data.egp(5), occurred_on: '2026-12-03' } as const
    expect(startOf({ ...late!, transaction }, data.today)).toEqual({ amount: data.egp(5), occurred_on: '2026-12-03', account_id: 'other' })
  })
})

describe('the rhythm', () => {
  const [rent] = data.items
  it('is the same as long as neither it nor the day is another', () => {
    expect(isSameRhythm(rent!, { frequency: 'monthly', interval: 1, day: '2027-01-01' })).toBe(true)
    expect(isSameRhythm(rent!, { frequency: 'monthly', interval: 1, day: '' })).toBe(true)
    expect(isSameRhythm(rent!, { frequency: 'monthly', interval: 1, day: '2027-01-02' })).toBe(false)
    expect(isSameRhythm(rent!, { frequency: 'monthly', interval: 2, day: '2027-01-01' })).toBe(false)
  })
  it('survives the way through the list of the usual ones', () => {
    for (const key of usualRhythms) expect(rhythmKey(rhythmOf(key))).toBe(key)
  })
  it('counts in whole numbers', () => {
    expect([1, 366].every((value) => isWholeUpTo(value, 366))).toBe(true)
    expect([null, 0, 1.5, 367, Number.NaN].some((value) => isWholeUpTo(value, 366))).toBe(false)
  })
})

it('offers only the kinds that go the same way', () => {
  expect(kindsOf('inflow')).toEqual(['salary', 'recurring_income'])
  expect(kindsOf(null)).toHaveLength(5)
})
