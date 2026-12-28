import { describe, expect, it } from 'vitest'
import { formatDecimal, readNumber, trimZeros } from '../app/utils/decimals'
import { fromMinorUnits, toMinorUnits } from '../app/utils/money-input'

const read = (text: string): string | null => {
  const typed = readNumber(text)
  return typed && `${typed.negative ? '-' : ''}${typed.whole}${typed.fraction ? `.${typed.fraction}` : ''}`
}

describe('readNumber', () => {
  it.each([
    ['1250.50', '1250.50'],
    ['1,250.50', '1250.50'],
    [' 1 250 000 ', '1250000'],
    ['1\u00a0250.5', '1250.5'],
    ["1'250'000.25", '1250000.25'],
    ['007', '7'],
    ['0', '0'],
    ['.5', '0.5'],
    ['5.', '5'],
    ['-12', '-12'],
    ['\u221212', '-12'],
    // Arabic and Persian digits, with the Arabic signs, also copied out of a right-to-left page.
    ['١٢٥٠٫٥٠', '1250.50'],
    ['١٬٢٥٠٬٠٠٠٫٧٥', '1250000.75'],
    ['۱۲۵۰', '1250'],
    ['\u200f١٢٫٥\u200e', '12.5'],
    ['١٢.٥', '12.5'],
    // A comma between thousands, and one that cannot be that.
    ['1,250', '1250'],
    ['١،٢٥٠', '1250'],
    ['12,5', '12.5'],
    ['12,50', '12.50'],
    ['0,500', '0.500'],
    ['1250,500', '1250.500'],
  ])('reads %s as %s', (text, expected) => expect(read(text)).toBe(expected))

  it.each(['', '-', '.', ',', 'abc', '12a', '1.2.3', '1.250,50', '1,25,000', '1,250,50', '12 50', '1,250 000', '1e5', '½', '--5', '9'.repeat(61)])('does not guess at %j', (text) => {
    expect(readNumber(text)).toBeNull()
  })

  it('says when there was a comma', () => {
    expect(readNumber('1,250')?.comma).toBe(true)
    expect(readNumber('1250.5')?.comma).toBe(false)
    expect(readNumber('12,505')?.asDecimal).toBe('12.505')
    expect(readNumber('-1,250')?.asDecimal).toBe('-1.250')
    for (const text of ['12,5', '1,250.5', '1,250,000', '1250']) expect(readNumber(text)?.asDecimal).toBeNull()
  })
})

describe('minor units', () => {
  it.each([
    ['12.5', 2, 1250],
    ['12.5', 3, 12500],
    ['12', 0, 12],
    ['12.50', 2, 1250],
    ['1.250', 3, 1250],
    ['0.005', 3, 5],
    ['0.05', 2, 5],
    // A float would make 113 of it.
    ['1.15', 2, 115],
    ['-0', 2, 0],
    ['-3.2', 2, -320],
    ['90071992547409.91', 2, Number.MAX_SAFE_INTEGER],
    ['12.345', 2, 'decimals'],
    ['12.5', 0, 'decimals'],
    // As they were typed: this is a thousand and 250 for many, not 1.25.
    ['1.250', 2, 'decimals'],
    ['1.000', 2, 'decimals'],
    ['12.00', 0, 'decimals'],
    ['90071992547409.92', 2, 'large'],
  ])('%s with %i decimals is %s', (text, exponent, expected) => {
    expect(toMinorUnits(readNumber(text)!, exponent)).toBe(expected)
  })

  it.each([
    [125050, 2, '1250.50'],
    [125000, 2, '1250'],
    [5, 3, '0.005'],
    [-5, 2, '-0.05'],
    [0, 2, '0'],
    [1250, 0, '1250'],
  ])('%i with %i decimals is typed %s', (amount, exponent, expected) => {
    expect(fromMinorUnits(amount, exponent)).toBe(expected)
    expect(toMinorUnits(readNumber(expected)!, exponent)).toBe(amount)
  })

  it('refuses an amount that is no integer', () => expect(() => fromMinorUnits(1.5, 2)).toThrow(TypeError))
})

describe('formatDecimal', () => {
  it.each([
    ['54.23000000', '54.23'],
    ['54.23570000', '54.24'],
    ['3.75128000', '3.7513'],
    ['9.99999000', '10'],
    ['89500.00000000', '89,500'],
    ['1650.34661000', '1,650.35'],
    ['0.01843998', '0.01844'],
    ['0.09999900', '0.1'],
    // Never zero.
    ['0.00000071', '0.00000071'],
    ['0.00000001', '0.00000001'],
  ])('%s shows as %s', (value, expected) => expect(formatDecimal(value)).toBe(expected))

  it('keeps every digit on request', () => {
    expect(formatDecimal('54.23571234', 'all')).toBe('54.23571234')
    expect(formatDecimal('1000000.50000000', 'all')).toBe('1,000,000.5')
    expect(trimZeros('100.00')).toBe('100')
  })
})
