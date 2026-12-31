import { describe, expect, it } from 'vitest'
import { asRowAgainst, farApart, invertExact, invertRate, pairRate, rateSides, readRate, todayIn } from '../app/utils/exchange-rates'
import { rate, today } from './fixtures/currency'

describe('readRate', () => {
  it.each([
    ['54.23', '54.23'],
    ['٨٩٬٥٠٠', '89500'],
    ['٠٫٠١٨٤', '0.0184'],
    ['54.230000000000', '54.23'],
    ['0.00000001', '0.00000001'],
    ['100,000,000', '100000000'],
  ])('%s goes to the API as %s', (text, expected) => expect(readRate(text)).toEqual({ rate: expected, problem: null }))

  it.each([
    ['', 'number'],
    ['x', 'number'],
    ['0', 'zero'],
    ['-5', 'zero'],
    ['0.000000001', 'decimals'],
    ['100000000.1', 'large'],
    ['9999999999', 'large'],
  ])('%j is refused: %s', (text, problem) => expect(readRate(text)).toEqual({ rate: null, problem }))
})

describe('a rate the other way round', () => {
  it.each([
    // What was typed comes back out of the eight decimals the API keeps.
    ['0.00001117', '89500', true],
    ['0.00000071', '1400000', true],
    ['0.01843998', '54.23', false],
    ['0.26666667', '3.75', false],
    ['1.00000000', '1', false],
    ['0.00000001', '100000000', true],
    ['100000000.00000000', '0.00000001', false],
  ])('%s is %s', (value, expected, approximate) => expect(invertRate(value)).toEqual({ rate: expected, approximate }))

  it('never gives a number that would not round to the rate', () => {
    for (const value of ['0.00060593', '0.35120000', '54.23000000', '176.58743081', '3.00000000', '0.00012345']) {
      const [whole, fraction = ''] = invertRate(value).rate.split('.')
      const inverse = BigInt(whole + fraction)
      const back = (2n * 10n ** BigInt(8 + fraction.length) + inverse) / (2n * inverse)
      expect(back).toBe(BigInt(value.replace('.', '')))
    }
  })

  it('is exact for a number that is being typed', () => {
    expect(invertExact('89500')).toBe('0.0000111731843575')
    expect(invertExact('0.00000001')).toBe('100000000')
  })
})

describe('rateSides', () => {
  const said = (value: Parameters<typeof rateSides>[0]) => rateSides(value).map((side) => `1 ${side.unit} ${side.approximate ? '≈' : '='} ${side.number} ${side.currency}`)

  it('starts with the number that is not below 1', () => {
    expect(said(rate())).toEqual(['1 USD = 54.23 EGP', '1 EGP = 0.01844 USD'])
    expect(said(rate({ base: 'LBP', rate: '0.00060592' }))).toEqual(['1 EGP ≈ 1,650.38 LBP', '1 LBP = 0.0006059 EGP'])
  })

  it("starts with the workspace's own rate as it was typed, digit for digit", () => {
    expect(said(rate({ rate: '54.23571000', source: 'override' }))[0]).toBe('1 USD = 54.23571 EGP')
    expect(said(rate({ base: 'JPY', rate: '0.35120000', source: 'override' }))[0]).toBe('1 JPY = 0.3512 EGP')
    expect(said(rate({ base: 'LBP', quote: 'USD', rate: '0.00001117', source: 'override', derived: true }))[0]).toBe('1 USD ≈ 89,500 LBP')
  })

  it('turns a saved rate into a row of the list', () => {
    const saved = rate({ base: 'USD', quote: 'LBP', rate: '89500.00000000', source: 'override', provider: null })
    expect(asRowAgainst('USD', saved)).toEqual({ ...saved, base: 'LBP', quote: 'USD', rate: '0.00001117', derived: true })
    expect(asRowAgainst('LBP', saved)).toBe(saved)
  })

  it('knows a rate that is the wrong way round', () => {
    expect(farApart('54.23', '0.01844')).toBe(true)
    expect(farApart('60', '54.23')).toBe(false)
  })
})

describe('pairRate', () => {
  const day = {
    on: today,
    base: 'EGP',
    rates: [rate(), rate({ base: 'EUR', rate: '63.71000000', rate_on: '2026-12-18' }), rate({ base: 'SAR', rate: '14.50000000', source: 'override', provider: null }), rate({ base: 'LBP', rate: '0.00060592' })],
  }

  it('is the row, or the row turned round', () => {
    expect(pairRate(day, 'USD', 'EGP')).toMatchObject({ rate: '54.23', rate_on: today, source: 'feed', derived: false })
    expect(pairRate(day, 'EGP', 'USD')).toMatchObject({ base: 'EGP', quote: 'USD', rate: '0.01843998', derived: true })
    // Turned round from what was typed as 1 SAR = 14.5 EGP.
    expect(pairRate(day, 'EGP', 'SAR')).toMatchObject({ source: 'override', derived: true })
  })

  it('goes over the base currency between two others, dated by the older one', () => {
    expect(pairRate(day, 'EUR', 'USD')).toMatchObject({ rate: '1.17481099', rate_on: '2026-12-18', source: 'feed', derived: true })
    expect(pairRate(day, 'USD', 'LBP')?.approximate).toBe(true)
  })

  it("does not take the workspace's own rate for another pair", () => expect(pairRate(day, 'USD', 'SAR')).toBeNull())
  it('is null when a currency has no rate', () => expect(pairRate(day, 'JPY', 'EGP')).toBeNull())
  it('is 1 to itself', () => expect(pairRate(day, 'JPY', 'JPY')).toMatchObject({ rate: '1', source: 'same' }))
})

it('knows the day in a timezone', () => {
  const now = new Date('2026-12-22T22:30:00Z')
  expect(todayIn('Africa/Cairo', now)).toBe('2026-12-23')
  expect(todayIn('America/New_York', now)).toBe('2026-12-22')
  expect(todayIn('No/Where', now)).toMatch(/^2026-12-2[23]$/)
})
