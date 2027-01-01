import { describe, expect, it } from 'vitest'
import { isSameRhythm, isWholeUpTo, kindsOf, numberOf, restOf, rhythmKey, rhythmOf, startOf, usualRhythms } from '../app/utils/scheduled'
import type { ScheduledItem } from '../app/types/scheduled'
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

describe('what is still to come', () => {
  const [rent] = data.items
  const plan = (changes: Partial<ScheduledItem['schedule']>) => ({ ...rent!.schedule, ...changes })
  it('is without the days that were recorded ahead, and without those that passed', () => {
    const answer = { days: ['2027-01-01', '2027-02-01', '2027-03-01'], count: 12, last_on: '2027-09-01' }
    expect(restOf(answer, plan({ continues_on: '2027-02-01', last_on: '2027-09-01' }))).toEqual({ days: ['2027-02-01', '2027-03-01'], count: 8, last_on: '2027-09-01' })
  })
  it('has no number when it goes on', () => {
    expect(restOf({ days: ['2027-01-01', '2027-02-01'], count: null, last_on: null }, plan({}))).toEqual({ days: ['2027-01-01', '2027-02-01'], count: null, last_on: null })
  })
  it('is nothing when the new end is before the next day', () => {
    expect(restOf({ days: ['2027-01-01'], count: 4, last_on: '2027-01-01' }, plan({ continues_on: '2027-02-01' }))).toEqual({ days: [], count: null, last_on: null })
  })
  it('begins after the last day of one that was over', () => {
    const answer = { days: ['2026-12-31', '2027-01-31', '2027-02-28'], count: 5, last_on: '2027-02-28' }
    expect(restOf(answer, plan({ starts_on: '2026-10-31', continues_on: null, last_on: '2026-12-31' }))).toEqual({ days: ['2027-01-31', '2027-02-28'], count: 2, last_on: '2027-02-28' })
  })
  it('names the next day also when more were recorded than the answer names', () => {
    const answer = { days: ['2027-01-01', '2027-01-08'], count: 20, last_on: '2027-05-14' }
    const weekly = plan({ frequency: 'weekly', starts_on: '2027-01-01', continues_on: '2027-01-15', last_on: '2027-05-14' })
    expect(restOf(answer, weekly)).toEqual({ days: ['2027-01-15'], count: 18, last_on: '2027-05-14' })
    expect(restOf(answer, { ...weekly, continues_on: null, last_on: '2027-01-08' })).toBeNull()
  })
  it('is counted in the steps of each rhythm', () => {
    expect(numberOf({ frequency: 'custom', interval: 30, starts_on: '2026-12-22' }, '2027-02-20')).toBe(2)
    expect(numberOf({ frequency: 'weekly', interval: 2, starts_on: '2026-12-22' }, '2027-01-19')).toBe(2)
    expect(numberOf({ frequency: 'monthly', interval: 3, starts_on: '2026-08-31' }, '2027-02-28')).toBe(2)
    expect(numberOf({ frequency: 'quarterly', interval: 1, starts_on: '2026-08-31' }, '2027-02-28')).toBe(2)
    expect(numberOf({ frequency: 'yearly', interval: 1, starts_on: '2024-02-29' }, '2027-02-28')).toBe(3)
  })
})

it('offers only the kinds that go the same way', () => {
  expect(kindsOf('inflow')).toEqual(['salary', 'recurring_income'])
  expect(kindsOf(null)).toHaveLength(5)
})
