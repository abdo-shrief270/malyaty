/**
 * Divides an amount in minor units by weights, as the API does (packages/contracts/openapi/shared_expenses.yaml): every
 * part is rounded down, then one minor unit goes to each of those that lost the most by it, the first ones first. The parts add up
 * to the amount. In whole numbers throughout, also where the amount times a weight is more than a number can hold.
 */
export function divideAmount(total: number, weights: number[]): number[] {
  const whole = weights.reduce((sum, weight) => sum + weight, 0)
  if (!whole) return weights.map(() => 0)
  const parts = weights.map((weight, at) => {
    const exact = BigInt(total) * BigInt(weight)
    return { at, amount: Number(exact / BigInt(whole)), lost: exact % BigInt(whole) }
  })
  const left = total - parts.reduce((sum, { amount }) => sum + amount, 0)
  // Array.sort() keeps the order of those that lost as much.
  const first = new Set([...parts].sort((a, b) => (a.lost === b.lost ? 0 : a.lost > b.lost ? -1 : 1)).slice(0, left).map(({ at }) => at))
  return parts.map(({ at, amount }) => amount + (first.has(at) ? 1 : 0))
}

export const WHOLE_PERCENT = 100_00

/** `33.33` as 3333 hundredths, read as people type it; null when it is no percentage with at most two decimals. */
export function readPercentHundredths(text: string): number | null {
  const typed = readNumber(text.replace(/[%٪]/g, ''))
  if (!typed || typed.negative || typed.fraction.length > 2 || typed.whole.length > 3) return null
  const hundredths = Number(typed.whole + typed.fraction.padEnd(2, '0'))
  return hundredths <= WHOLE_PERCENT ? hundredths : null
}

/** 3333 as `33.33`, 5000 as `50`: how the API takes it. */
export function percentText(hundredths: number): string {
  const [whole, fraction] = [Math.floor(hundredths / 100), hundredths % 100]
  return fraction ? `${whole}.${String(fraction).padStart(2, '0')}` : String(whole)
}
