import { toMinorUnits } from '../../../currency/app/utils/money-input'
import { readNumber } from '../../../currency/app/utils/decimals'

// What the lines of an invoice come to, in whole minor units as the API works it out (invoicing.yaml), so that the preview
// says the same. Quantities are hundredths: "2.5" is 250.

/** The most the API takes in one amount. */
export const MAX_INVOICE_AMOUNT = 999_999_999_999_999

/** The hundredths of a quantity as it is typed: more than zero, at most two decimals and nine digits before them. */
export function readQuantity(text: string): number | null {
  const typed = readNumber(text)
  if (!typed || typed.negative) return null
  const hundredths = toMinorUnits(typed, 2)
  return typeof hundredths === 'number' && hundredths > 0 && hundredths < 100_000_000_000 ? hundredths : null
}

/** As the API writes it, with no decimals or with both: `1`, `2.50`. */
export function quantityText(hundredths: number): string {
  const rest = hundredths % 100
  return `${(hundredths - rest) / 100}${rest ? `.${String(rest).padStart(2, '0')}` : ''}`
}

/** Minutes as hundredths of an hour, half of one rounded up: 50 minutes are 83. */
export function hoursOf(minutes: number): number {
  const doubled = minutes * 10 + 3
  return (doubled - (doubled % 6)) / 6
}

/** `quantity` times the price of one, half a unit rounded up; null when it is more than an amount can be. */
export function lineAmount(hundredths: number, unit: number): number | null {
  const amount = (BigInt(hundredths) * BigInt(unit) + 50n) / 100n
  return amount > BigInt(MAX_INVOICE_AMOUNT) ? null : Number(amount)
}

/** The sum; null when it, or one of them, is more than an amount can be. */
export function sumOfAmounts(amounts: readonly (number | null)[]): number | null {
  let sum = 0n
  for (const amount of amounts) {
    if (amount === null) return null
    sum += BigInt(amount)
  }
  return sum > BigInt(MAX_INVOICE_AMOUNT) ? null : Number(sum)
}
