import type { TypedNumber } from './decimals'

// Between what is typed in a <MoneyInput> and the integer in minor units the API takes (CLAUDE.md rule 3).

/** Why what is typed is no amount in this currency. */
export type MoneyProblem = 'number' | 'negative' | 'decimals' | 'large'

/**
 * The amount in minor units. Decimals count as they were typed: `1.250` has one too many for EGP, because whoever typed
 * it more likely meant a thousand than 1.25.
 */
export function toMinorUnits(typed: TypedNumber, exponent: number): number | MoneyProblem {
  if (typed.fraction.length > exponent) return 'decimals'
  const units = BigInt(typed.whole + typed.fraction.padEnd(exponent, '0'))
  if (units > BigInt(Number.MAX_SAFE_INTEGER)) return 'large'
  return typed.negative && units > 0n ? -Number(units) : Number(units)
}

/** The amount as somebody would type it: `1250.50`. */
export function fromMinorUnits(amount: number, exponent: number): string {
  if (!Number.isSafeInteger(amount)) throw new TypeError('A money amount is an integer in minor units.')
  const digits = String(Math.abs(amount)).padStart(exponent + 1, '0')
  const whole = exponent ? digits.slice(0, -exponent) : digits
  const fraction = exponent ? digits.slice(-exponent) : ''
  return `${amount < 0 ? '-' : ''}${whole}${/[1-9]/.test(fraction) ? `.${fraction}` : ''}`
}
