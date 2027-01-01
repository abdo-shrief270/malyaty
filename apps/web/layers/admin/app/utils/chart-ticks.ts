/** The round values of an axis that starts at 0 and has room for `highest`: 16 gives 0, 5, 10, 15 and 20. */
export function valueTicks(highest: number, { whole = true } = {}): number[] {
  if (highest <= 0) return [0, 1]
  const size = 10 ** Math.floor(Math.log10(highest / 4))
  const step = [1, 2, 5, 10].map((part) => part * size).find((candidate) => (!whole || candidate >= 1) && highest / candidate <= 4) ?? 1
  return Array.from({ length: Math.ceil(highest / step) + 1 }, (_, index) => Number((index * step).toPrecision(12)))
}
