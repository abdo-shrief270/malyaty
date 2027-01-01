// The shape of the line chart: positions in percent of its box, which is laid out from left to right in both languages.
// Amounts are minor units. They are only divided here to place a point, never to show or to add up an amount.

export interface ForecastTick {
  /** In minor units. */
  value: number
  /** Percent from the top. */
  y: number
}
export type ForecastUnit = 'one' | 'k' | 'm'

const INTERVALS = 3

/** The lines of the grid: round numbers, always with zero, a little more than what is shown. */
export function forecastTicks(values: number[], unit: number): { ticks: ForecastTick[]; low: number; high: number } {
  const [least, most] = [Math.min(0, ...values), Math.max(0, ...values)]
  const rough = Math.max((most - least) / INTERVALS, unit)
  const power = 10 ** Math.floor(Math.log10(rough))
  const step = ([1, 2, 5, 10].find((nice) => nice * power >= rough) ?? 10) * power
  const [low, high] = [Math.floor(least / step) * step, Math.max(Math.ceil(most / step), least < 0 ? 0 : 1) * step]
  const ticks: ForecastTick[] = []
  for (let value = low; value <= high; value += step) ticks.push({ value, y: 100 - ((value - low) / (high - low)) * 100 })
  return { ticks, low, high }
}

/** What the numbers beside the grid count in. */
export function forecastUnit(ticks: ForecastTick[], unit: number): ForecastUnit {
  const step = ticks.length > 1 ? (ticks[1]!.value - ticks[0]!.value) / unit : 1
  return step >= 1_000_000 ? 'm' : step >= 1000 ? 'k' : 'one'
}

/** `20k`, `1.5m`, `500`. */
export function forecastTickText(value: number, unit: number, counts: ForecastUnit): string {
  const size = { one: 1, k: 1000, m: 1_000_000 }[counts]
  const text = new Intl.NumberFormat('en-US', { maximumFractionDigits: 1 }).format(Math.abs(value) / unit / size)
  return `${value < 0 ? '-' : ''}${text}${value && counts !== 'one' ? counts : ''}`
}

export const forecastX = (index: number, count: number): number => (count > 1 ? (index / (count - 1)) * 100 : 0)
export const forecastY = (value: number, low: number, high: number): number => 100 - ((value - low) / (high - low)) * 100

/** A line that stays as it is until the day something moves. In the numbers of a box of 100 by 100. */
export function forecastLine(values: number[], low: number, high: number): string {
  const at = (number: number): string => String(Math.round(number * 1000) / 1000)
  let path = ''
  values.forEach((value, index) => {
    const y = at(forecastY(value, low, high))
    if (!index) path = `M0 ${y}`
    else if (value !== values[index - 1]) path += `H${at(forecastX(index, values.length))}V${y}`
  })
  return `${path}H100`
}

/** The days with a name under the chart: the first ones of months, not too close to its ends or to each other. */
export function forecastMonthDays(days: string[]): number[] {
  const firsts = days.flatMap((day, index) => (day.endsWith('-01') && index ? [index] : []))
  const every = firsts.length > 7 ? 3 : firsts.length > 4 ? 2 : 1
  return firsts.filter((index, at) => at % every === every - 1).filter((index) => {
    const x = forecastX(index, days.length)
    return x >= 17 && x <= 83
  })
}
