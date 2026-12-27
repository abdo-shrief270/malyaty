import { describe, expect, it } from 'vitest'
import { chartShape, chartTicks } from '../app/utils/columns'
import { bucketTick, daysProblem, formatBucket, formatDays, isReportDay, lastReportDay, periodDays } from '../app/utils/report-periods'
import { formatShare } from '../app/utils/shares'

describe('periods', () => {
  it.each([
    ['this-month', '2028-02-29', { from: '2028-02-01', to: '2028-02-29' }],
    ['last-month', '2026-01-31', { from: '2025-12-01', to: '2025-12-31' }],
    ['this-year', '2026-03-10', { from: '2026-01-01', to: '2026-12-31' }],
    ['last-12-months', '2026-12-22', { from: '2026-01-01', to: '2026-12-31' }],
    ['last-12-months', '2026-03-31', { from: '2025-04-01', to: '2026-03-31' }],
  ] as const)('%s on %s', (period, today, days) => expect(periodDays(period, today)).toEqual(days))

  it('knows a day from what only looks like one', () => {
    expect(['2026-02-28', '2026-02-30', '2026-13-01', '0002-01-01', 'today', ''].map(isReportDay)).toEqual([true, false, false, false, false, false])
  })

  it('takes five years and no day more, as the API does', () => {
    expect(lastReportDay('2021-12-23')).toBe('2026-12-22')
    expect(lastReportDay('2024-02-29')).toBe('2029-02-27')
    expect(lastReportDay('2022-01-01')).toBe('2026-12-31')
    expect(daysProblem('2022-01-01', '2026-12-31')).toBeNull()
    expect(daysProblem('2022-01-01', '2027-01-01')).toBe('too_long')
    expect(daysProblem('2022-01-02', '2022-01-01')).toBe('ends_before')
    expect(daysProblem('', '2022-01-01')).toBe('missing')
  })

  it('names months, weeks and what is cut off', () => {
    const plain = (text: string) => text.replace(/[\s\u2009]+/g, ' ').replace(/ ?– ?/g, '-')
    expect(formatBucket({ from: '2026-12-01', to: '2026-12-31', is_partial: false }, 'month', 'en')).toBe('Dec 2026')
    expect(formatBucket({ from: '2026-12-01', to: '2026-12-31', is_partial: false }, 'month', 'ar')).toBe('ديسمبر 2026')
    const week = { from: '2026-12-05', to: '2026-12-11' }
    expect([bucketTick(week, 'week', 'en'), bucketTick(week, 'week', 'ar'), bucketTick(week, 'month', 'en')]).toEqual(['5 Dec', '5 ديسمبر', 'Dec 2026'])
    expect(plain(formatBucket({ from: '2026-12-10', to: '2026-12-31', is_partial: true }, 'month', 'en'))).toBe('10-31 Dec 2026')
    expect(plain(formatDays({ from: '2026-11-28', to: '2026-12-04' }, 'en'))).toBe('28 Nov-4 Dec 2026')
    expect(plain(formatDays({ from: '2026-12-04', to: '2026-12-04' }, 'en'))).toBe('4 Dec 2026')
  })
})

describe('shares', () => {
  it('are whole hundredths of a percent', () => expect([3425, 10_000, 5].map((share) => formatShare(share, 'en'))).toEqual(['34.3%', '100%', '0.1%']))
})

describe('the chart', () => {
  const column = (key: string, ...values: number[]) => ({ key, tick: key, title: key, bars: values.map((value) => ({ tone: value > 0 ? ('in' as const) : ('out' as const), value })) })

  it('has what is above zero on the line and what is below under it, by one scale', () => {
    const { line, bars } = chartShape([column('a', 300, -100), column('b', 150)])
    expect(line).toBe(75)
    expect(bars.map(({ y, height }) => [y, height])).toEqual([[0, 75], [75, 25], [37.5, 37.5]])
  })

  it('draws a line for nothing, and is no wall with one column', () => {
    expect(chartShape([column('a', 0, 0)])).toEqual({ line: 100, bars: [] })
    expect(chartShape([column('a', 5)]).bars[0]!.width).toBeLessThan(10)
  })

  it('stays inside itself with the largest amounts and 60 months', () => {
    const { bars } = chartShape(Array.from({ length: 60 }, (_, index) => column(String(index), 9_007_199_254_740_991, index ? -9_007_199_254_740_991 : -1)))
    expect(bars).toHaveLength(120)
    for (const { x, y, width, height } of bars) {
      expect(height).toBeGreaterThanOrEqual(0.6)
      expect(Math.min(x, y)).toBeGreaterThanOrEqual(0)
      expect(Math.max(x + width, y + height)).toBeLessThanOrEqual(101)
    }
  })

  it('names the first, the last and one or two between', () => {
    expect([1, 4, 5, 12, 60].map(chartTicks)).toEqual([[0], [0, 1, 2, 3], [0, 2, 4], [0, 4, 7, 11], [0, 20, 39, 59]])
  })
})
