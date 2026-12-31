import { describe, expect, it } from 'vitest'
import { divideAmount, percentText, readPercentHundredths } from '#layers/shared_expenses/app/utils/division'

// The rule of /packages/contracts/openapi/shared_expenses.yaml, with the numbers of the API's own tests.
describe('how an amount is divided', () => {
  it.each([
    ['three ways', 1000, [1, 1, 1], [334, 333, 333]],
    ['evenly', 135_000, [1, 1, 1], [45_000, 45_000, 45_000]],
    ['without whoever paid', 1000, [0, 1, 1, 1], [0, 334, 333, 333]],
    ['by percent, the most lost first', 100, [3333, 3333, 3334], [33, 33, 34]],
    ['by percent, half a minor unit each', 101, [5000, 5000], [51, 50]],
    ['less than there are people', 2, [1, 1, 1], [1, 1, 0]],
    ['among nobody', 500, [0, 0], [0, 0]],
  ])('%s', (_name, total, weights, parts) => {
    expect(divideAmount(total, weights)).toEqual(parts)
  })

  it('counts exactly at the end of what a number holds', () => {
    expect(divideAmount(Number.MAX_SAFE_INTEGER, [3333, 3333, 3334])).toEqual([3_002_099_511_605_172, 3_002_099_511_605_172, 3_003_000_231_530_647])
  })
})

describe('a percentage', () => {
  it.each([
    ['33.33', 3333],
    ['٣٣٫٥', 3350],
    ['50 %', 5000],
    ['100', 10_000],
    ['0', 0],
    ['100.01', null],
    ['33.333', null],
    ['-5', null],
    ['x', null],
    ['', null],
  ])('reads %s', (text, hundredths) => {
    expect(readPercentHundredths(text)).toBe(hundredths)
  })

  it('is written as the API takes it', () => {
    expect([3333, 3350, 5000, 5, 10_000, 0].map(percentText)).toEqual(['33.33', '33.50', '50', '0.05', '100', '0'])
  })
})
