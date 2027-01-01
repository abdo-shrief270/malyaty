import { describe, expect, it } from 'vitest'
import { dayOfHijri, hijriOf } from '../app/utils/hijri'
import { fixedZakat, openZakat } from '../app/utils/zakat'
import * as data from './fixtures/zakat'

describe('the hijri calendar', () => {
  it.each([['2027-02-08', 1448, 9, 1], ['2026-02-18', 1447, 9, 1], ['2026-06-16', 1448, 1, 1]])('%s', (on, year, month, day) => {
    expect(hijriOf(on)).toEqual({ year, month, day })
    expect(dayOfHijri({ year, month, day })).toBe(on)
  })
  it('goes there and back for every day of thirty years', () => {
    const wrong: string[] = []
    for (let at = Date.UTC(2010, 0, 1); at < Date.UTC(2040, 0, 1); at += 86_400_000) {
      const on = new Date(at).toISOString().slice(0, 10)
      if (dayOfHijri(hijriOf(on)) !== on) wrong.push(on)
    }
    expect(wrong).toEqual([])
  })
  it('knows which months have no thirtieth', () => {
    const last = (month: number) => dayOfHijri({ year: 1447, month, day: 30 })
    const long = Array.from({ length: 12 }, (_, index) => last(index + 1)).filter(Boolean)
    expect(long.length === 6 || long.length === 7).toBe(true)
  })
})

describe('the zakat that is fixed', () => {
  const kept = data.calculation({ id: data.ids.now, due: data.egp(1_000) })
  const paid = (amount: number, counts = true) => data.calculation({ id: data.ids.now, due: data.egp(1_000), payments: [data.payment(data.ids.payment, amount, '2026-12-22', { counts })] })
  it.each([
    ['nothing was paid of it', kept, '2027-02-08', false],
    ['a part was paid', paid(400), '2027-02-08', true],
    ['all was paid, for the day to come', paid(1_000), '2027-02-08', true],
    ['all was paid, and nobody knows the day', paid(1_000), null, false],
    ['a part was paid, and nobody knows the day', paid(400), null, true],
    ['a payment waits', paid(1_000, false), null, true],
  ] as const)('%s', (_name, calculation, dueOn, isFixed) => expect(fixedZakat({ calculation, due_on: dueOn })).toBe(isFixed ? calculation : null))
  it('leaves what waits out of what can be paid', () => expect([openZakat(paid(400)), openZakat(paid(300, false))]).toEqual([data.egp(600), data.egp(700)]))
})
