import { describe, expect, it } from 'vitest'
import { currencyExponent, currencyLabel, formatMoney, moneyParts, setCurrencyExponent } from '../../app/utils/money'

describe('money', () => {
  it.each([
    [425000, 'EGP', 'en', 'EGP 4,250'],
    [425000, 'EGP', 'ar', '4,250 ج.م'],
    [125050, 'EGP', 'en', 'EGP 1,250.50'],
    [5, 'EGP', 'en', 'EGP 0.05'],
    [0, 'EGP', 'en', 'EGP 0'],
    [-125050, 'EGP', 'en', 'EGP -1,250.50'],
    // Three decimals and none: the exponent comes from the currency, not from a guess.
    [1250500, 'KWD', 'en', 'KWD 1,250.500'],
    [1250, 'JPY', 'en', 'JPY 1,250'],
  ])('%i minor units of %s in %s', (amount, currency, locale, expected) => {
    expect(formatMoney(amount, currency, locale)).toBe(expected)
  })

  it('keeps a currency in Latin letters together inside Arabic text', () => {
    expect(formatMoney(425000, 'USD', 'ar')).toBe(`4,250 \u2066${currencyLabel('USD', 'ar')}\u2069`)
  })

  it('keeps every digit of amounts a float would round', () => {
    expect(formatMoney(Number.MAX_SAFE_INTEGER, 'EGP', 'en')).toBe('EGP 90,071,992,547,409.91')
  })

  it('marks incoming amounts and can keep the decimals', () => {
    expect(moneyParts(5000, 'EGP', 'en', { plus: true, decimals: 'always' })).toMatchObject({ sign: '+', number: '50.00' })
    expect(moneyParts(0, 'EGP', 'en', { plus: true }).sign).toBe('')
  })

  it('refuses an amount that is not in minor units', () => {
    expect(() => moneyParts(12.5, 'EGP', 'en')).toThrow(TypeError)
  })

  it('uses two decimals for an unknown code, and the exponent of the API when it is given', () => {
    expect(currencyExponent('not a code')).toBe(2)
    setCurrencyExponent('XPT', 4)
    expect(formatMoney(12345, 'XPT', 'en')).toBe('XPT 1.2345')
  })

  it('names the currency in Arabic', () => {
    expect(currencyLabel('SAR', 'ar')).toBe('ر.س')
    expect(currencyLabel('SAR', 'en')).toBe('SAR')
  })
})
