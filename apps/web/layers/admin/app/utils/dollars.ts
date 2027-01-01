// What Claude costs, as the whole panel shows it. Amounts are whole millionths of a US dollar and stay whole numbers until
// they are text. In a sentence or a tile use `dollars()` of useAdminLabels(), which also keeps its direction.

const MICROS = 1_000_000

/** `$41.80`. Under ten cents with three decimals, since one message costs about one cent, and never `$0.00` for what cost something. */
export function formatMicros(micros: number, decimals = micros !== 0 && micros < MICROS / 10 ? 3 : 2): string {
  const step = 10 ** (6 - decimals)
  const rounded = Math.round(micros / step)
  if (micros > 0 && rounded === 0) return `<$${plainMicros(step)}`
  const digits = String(rounded).padStart(decimals + 1, '0')
  const [whole, rest] = [digits.slice(0, digits.length - decimals), digits.slice(digits.length - decimals)]
  return `$${whole.replace(/\B(?=(\d{3})+$)/g, ',')}${rest && `.${rest}`}`
}

/** Without decimals that say nothing, for a field or an axis: `60`, `62.50`, `0.002`. */
export function plainMicros(micros: number): string {
  const digits = String(micros).padStart(7, '0')
  const rest = digits.slice(-6).replace(/0+$/, '')
  return `${digits.slice(0, -6)}${rest && `.${rest.padEnd(2, '0')}`}`
}
