import { expect, it } from 'vitest'
import { twoFactorAnswer } from '../../app/utils/two-factor'

it.each([
  ['123456'],
  ['123 456'],
  [' 123-456\n'],
  ['\u0661\u0662\u0663\u0664\u0665\u0666'],
  ['\u06F1\u06F2\u06F3 \u06F4\u06F5\u06F6'],
  ['\u200F123\u00A0456\u200E'],
])('reads the code from %j', (typed) => {
  expect(twoFactorAnswer(typed)).toEqual({ code: '123456' })
})

it('keeps the letters and the dash of a recovery code', () => {
  expect(twoFactorAnswer(' \u200Eab\u06612c-d3e4f ', true)).toEqual({ recovery_code: 'ab12c-d3e4f' })
})
