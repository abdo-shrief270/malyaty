import { describe, expect, it } from 'vitest'
import { stillToCome } from '../app/utils/projects'
import { addDays, daysBetween, percentOf, weekStart } from '../app/utils/work'
import * as data from './fixtures/projects'

describe('days', () => {
  it('start the week on Saturday', () => {
    expect(['2026-12-19', '2026-12-20', '2026-12-25'].map(weekStart)).toEqual(Array(3).fill('2026-12-19'))
    expect(weekStart('2026-12-26')).toBe('2026-12-26')
  })
  it('go over the end of a month and a year', () => {
    expect(addDays('2026-12-31', 1)).toBe('2027-01-01')
    expect(addDays('2027-03-01', -1)).toBe('2027-02-28')
    expect(daysBetween('2026-12-22', '2027-01-05')).toBe(14)
  })
})

it('works out a part in whole percent, also of the largest amounts', () => {
  expect(percentOf(1, 3)).toBe(33)
  expect(percentOf(Number.MAX_SAFE_INTEGER, Number.MAX_SAFE_INTEGER)).toBe(100)
  expect([percentOf(5, 3), percentOf(-1, 3), percentOf(1, 0)]).toEqual([100, 0, 0])
})

describe('what is still to come', () => {
  const [website, menu, brand] = data.projects
  it('is the planned stages', () => expect(stillToCome(website!)).toEqual(data.egp(1_500_000)))
  it('is the rest of the price without stages, and never less than nothing', () => {
    expect(stillToCome({ ...brand!, amounts: { ...brand!.amounts, billed: data.egp(1_000_000) } })).toEqual(data.egp(850_000))
    expect(stillToCome({ ...brand!, amounts: { ...brand!.amounts, billed: data.egp(2_000_000) } })).toEqual(data.egp(0))
  })
  it('is not known by the hour', () => expect(stillToCome(menu!)).toBeNull())
})
