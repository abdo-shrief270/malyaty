import { describe, expect, it } from 'vitest'
import { calendarWeeks } from '#layers/calendar/app/utils/calendar-month'
import { forecastLine, forecastMonthDays, forecastTickText, forecastTicks, forecastUnit } from '../app/utils/forecast-chart'
import { forecastDay, forecastMonthsTo, forecastWeekday } from '../app/utils/forecast-days'

describe('the chart', () => {
  it('has a grid of round numbers with zero in it', () => {
    const values = (...amounts: number[]) => forecastTicks(amounts.map((amount) => amount * 100), 100).ticks.map((tick) => tick.value / 100)
    expect(values(46_250, 1300)).toEqual([0, 20_000, 40_000, 60_000])
    expect(values(12_000, -17_950)).toEqual([-20_000, -10_000, 0, 10_000, 20_000])
    expect(values(0, 0)).toEqual([0, 1])
    expect(values(-300)).toEqual([-300, -200, -100, 0])
  })

  it('counts in thousands or millions where the steps are that large', () => {
    const text = (amount: number) => {
      const { ticks } = forecastTicks([amount * 100], 100)
      return ticks.map((tick) => forecastTickText(tick.value, 100, forecastUnit(ticks, 100)))
    }
    expect(text(900)).toEqual(['0', '500', '1,000'])
    expect(text(46_000)).toEqual(['0', '20k', '40k', '60k'])
    expect(text(2_900_000)).toEqual(['0', '1m', '2m', '3m'])
    expect(forecastTickText(-2_000_000, 100, 'k')).toBe('-20k')
  })

  it('draws steps', () => {
    expect(forecastLine([100, 100, 50, 100], 0, 100)).toBe('M0 0H66.667V50H100V0H100')
  })

  it('names the first days of months that have room', () => {
    const days = (count: number) => Array.from({ length: count }, (_, index) => new Date(Date.UTC(2027, 0, 12 + index)).toISOString().slice(0, 10))
    const named = (count: number) => forecastMonthDays(days(count)).map((index) => days(count)[index])
    expect(named(91)).toEqual(['2027-02-01', '2027-03-01'])
    expect(named(366)).toEqual(['2027-04-01', '2027-07-01', '2027-10-01'])
    expect(named(10)).toEqual([])
  })
})

describe('days', () => {
  it('leaves out the year of what is near', () => {
    expect(forecastDay('2027-01-28', '2027-01-12', 'en')).toBe('28 Jan')
    expect(forecastDay('2027-01-28', '2027-01-12', 'en', 'long')).toBe('28 January')
    expect(forecastDay('2027-01-28', '2027-01-12', 'ar')).toBe('28 يناير')
    expect(forecastDay('2028-01-12', '2027-01-12', 'en')).toBe('12 Jan 2028')
    expect(forecastWeekday('2027-01-14', 'ar')).toContain('الخميس')
  })

  it('knows how many months of the forecast reach a day', () => {
    expect(forecastMonthsTo('2027-01-12', '2027-01-28')).toBe(1)
    expect(forecastMonthsTo('2027-01-31', '2027-02-28')).toBe(1)
    expect(forecastMonthsTo('2027-01-31', '2027-03-01')).toBe(2)
    expect(forecastMonthsTo('2027-01-12', '2028-01-12')).toBe(12)
  })

  it('starts the weeks of a month on Saturday', () => {
    const weeks = calendarWeeks('2027-01')
    expect(weeks).toHaveLength(6)
    expect(weeks[0]!.map(({ day, isInside }) => `${day.slice(5)}${isInside ? '' : ' beside'}`)).toEqual(['12-26 beside', '12-27 beside', '12-28 beside', '12-29 beside', '12-30 beside', '12-31 beside', '01-01'])
    // February 2026 starts on a Sunday.
    expect(calendarWeeks('2026-02')[0]![1]).toEqual({ day: '2026-02-01', isInside: true })
  })
})
