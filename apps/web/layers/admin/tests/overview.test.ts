import { describe, expect, it } from 'vitest'
import { valueTicks } from '../app/utils/chart-ticks'
import { firstName } from '../app/utils/first-name'

describe('the lines of a chart', () => {
  it.each([
    [16, [0, 5, 10, 15, 20]],
    [20, [0, 5, 10, 15, 20]],
    [3, [0, 1, 2, 3]],
    [1, [0, 1]],
    [0, [0, 1]],
    [437, [0, 200, 400, 600]],
  ])('for %i', (highest, ticks) => expect(valueTicks(highest)).toEqual(ticks))

  it('may be parts of one for what is not counted', () => expect(valueTicks(0.71, { whole: false })).toEqual([0, 0.2, 0.4, 0.6, 0.8]))
})

describe('the first name', () => {
  it.each([
    ['Omar Hassan', 'Omar'],
    ['  منى   عادل ', 'منى'],
    ['عبد الرحمن علي', 'عبد الرحمن'],
    ['Abdel Rahman Ali', 'Abdel Rahman'],
    ['Sara', 'Sara'],
    ['', ''],
  ])('of %s', (name, first) => expect(firstName(name)).toBe(first))
})
