// The geometry of a line over time, in percent of its width and height. Amounts only become lengths here; no amount anybody reads is
// worked out from them.

export interface WorthChartPoint {
  on: string
  amount: number
}

export interface WorthChartShape {
  /** Where each point stands. */
  places: { x: number; y: number }[]
  /** What the area under the line stands on: zero when that is in sight, else the bottom. */
  floor: number
  /** The values beside the lines of the grid, in whole units of the currency. */
  ticks: { y: number; value: number }[]
}

/** 1, 2 or 5 and as many zeros as it takes, at least as large as what is asked for. */
function roundStep(least: number): number {
  const power = 10 ** Math.floor(Math.log10(least))
  return [1, 2, 5, 10].map((digit) => digit * power).find((step) => step >= least) ?? 10 * power
}

const time = (day: string): number => Date.parse(`${day}T00:00:00Z`)

/** `unit`: how many minor units one of the currency has. The earliest point comes first. */
export function worthChartShape(points: WorthChartPoint[], unit: number): WorthChartShape {
  const values = points.map((point) => point.amount / unit)
  const [least, most] = [Math.min(...values), Math.max(...values)]
  // A line that hardly moves is not blown up to a mountain, and one that does not move at all still has a place.
  const spread = Math.max(most - least, Math.abs(most) * 0.02, 1)
  const low = least >= 0 ? Math.max(0, least - spread * 0.25) : least - spread * 0.25
  const high = most + spread * 0.35
  const yOf = (value: number): number => 100 - ((value - low) / (high - low)) * 100
  const [from, to] = [time(points[0]!.on), time(points.at(-1)!.on)]
  const step = roundStep((high - low) / 4)
  const ticks: WorthChartShape['ticks'] = []
  for (let value = Math.ceil(low / step) * step; value <= high; value += step) ticks.push({ y: yOf(value), value: value || 0 })
  return {
    places: points.map((point, index) => ({ x: to > from ? ((time(point.on) - from) / (to - from)) * 100 : 50, y: yOf(values[index]!) })),
    floor: low < 0 ? yOf(Math.min(0, high)) : 100,
    ticks,
  }
}

/** How the values beside the grid are written: all of them in thousands or millions when they are that large. */
export function worthTickScale(ticks: { value: number }[]): { by: number; mark: '' | 'k' | 'M'; name: 'whole' | 'thousands' | 'millions' } {
  const largest = Math.max(0, ...ticks.map((tick) => Math.abs(tick.value)))
  if (largest >= 1_000_000) return { by: 1_000_000, mark: 'M', name: 'millions' }
  return largest >= 10_000 ? { by: 1_000, mark: 'k', name: 'thousands' } : { by: 1, mark: '', name: 'whole' }
}

/** The point nearest to a place between left (0) and right (100). */
export const nearestWorthPoint = (places: { x: number }[], x: number): number => places.reduce((best, place, index) => (Math.abs(place.x - x) < Math.abs(places[best]!.x - x) ? index : best), 0)
