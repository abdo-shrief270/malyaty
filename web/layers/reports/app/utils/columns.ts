// The geometry of the columns of a report's chart, in percent of its width and height. Amounts only become lengths here;
// no amount anybody reads is worked out from them.

export interface ChartColumn {
  key: string
  /** The name of the month or week, under the chart. */
  tick: string
  /** What it stands for with its amounts, for who points at it. The same numbers are in the table. */
  title: string
  /** Above the line when the value is above zero, below it otherwise. */
  bars: { tone: ChartTone; value: number }[]
}
export type ChartTone = 'in' | 'out' | 'balance'

export interface ChartBar {
  key: string
  tone: ChartTone
  x: number
  y: number
  width: number
  height: number
}

/** The widest a column gets, so that one month alone is no wall. */
const WIDEST = 7

export function chartShape(columns: ChartColumn[]): { line: number; bars: ChartBar[] } {
  const values = columns.flatMap((column) => column.bars.map((bar) => bar.value))
  const above = Math.max(0, ...values)
  const below = Math.max(0, ...values.map((value) => -value))
  const whole = above + below
  // Nothing at all still has its line.
  const line = whole ? (above / whole) * 100 : 100
  const step = 100 / columns.length
  const width = Math.min(step * 0.62, WIDEST)
  const bars = columns.flatMap((column, index) =>
    column.bars
      .filter((bar) => bar.value !== 0)
      .map((bar) => {
        // The smallest amount is still something.
        const height = Math.max((Math.abs(bar.value) / whole) * 100, 0.6)
        return { key: `${column.key}-${bar.tone}`, tone: bar.tone, x: (index + 0.5) * step - width / 2, y: bar.value > 0 ? line - height : line, width, height }
      }),
  )
  return { line, bars }
}

/** The columns that get their name under the chart: all of a few, else the first, the last and one or two between. */
export function chartTicks(count: number): number[] {
  if (count <= 4) return Array.from({ length: count }, (_, index) => index)
  const parts = count < 10 ? 2 : 3
  return Array.from({ length: parts + 1 }, (_, part) => Math.round((part * (count - 1)) / parts))
}
