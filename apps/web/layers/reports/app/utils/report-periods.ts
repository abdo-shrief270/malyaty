import type { Days, ReportInterval } from '../types/reports'

// The periods somebody can choose for a report, and the days they stand for. Days are plain (YYYY-MM-DD) and only ever
// counted in UTC, so no timezone moves them.

export const reportPeriods = ['this-month', 'last-month', 'this-year', 'last-12-months', 'days'] as const
export type ReportPeriodKey = (typeof reportPeriods)[number]

/** A report covers this many years at most (packages/contracts/openapi/reports.yaml). */
export const MAX_REPORT_YEARS = 5

const at = (day: string): Date => new Date(`${day}T00:00:00Z`)
const dayOf = (date: Date): string => date.toISOString().slice(0, 10)
const utc = (year: number, month: number, day: number): string => dayOf(new Date(Date.UTC(year, month, day)))

/** The first day of the month that is `months` away from the one of this day. */
const firstOfMonth = (day: string, months = 0): string => utc(at(day).getUTCFullYear(), at(day).getUTCMonth() + months, 1)
const lastOfMonth = (day: string, months = 0): string => utc(at(day).getUTCFullYear(), at(day).getUTCMonth() + months + 1, 0)

/** Whether this is a day the API takes. The 30th of February is none. */
export function isReportDay(day: string): boolean {
  if (!isEntryDay(day)) return false
  const date = at(day)
  return !Number.isNaN(date.getTime()) && dayOf(date) === day
}

/** The last day a report can have that starts on this one. */
export function lastReportDay(from: string): string {
  const date = at(from)
  const [year, month] = [date.getUTCFullYear() + MAX_REPORT_YEARS, date.getUTCMonth()]
  // The 29th of February becomes the 28th.
  const day = Math.min(date.getUTCDate(), at(utc(year, month + 1, 0)).getUTCDate())
  return utc(year, month, day - 1)
}

/** The days of a period on the day `today`. */
export function periodDays(period: Exclude<ReportPeriodKey, 'days'>, today: string): Days {
  const year = today.slice(0, 4)
  switch (period) {
    case 'this-month':
      return { from: firstOfMonth(today), to: lastOfMonth(today) }
    case 'last-month':
      return { from: firstOfMonth(today, -1), to: lastOfMonth(today, -1) }
    case 'this-year':
      return { from: `${year}-01-01`, to: `${year}-12-31` }
    case 'last-12-months':
      return { from: firstOfMonth(today, -11), to: lastOfMonth(today) }
  }
}

export type DaysProblem = 'missing' | 'ends_before' | 'too_long'

/** What is wrong with two days somebody typed; null when a report can have them. */
export function daysProblem(from: string, to: string): DaysProblem | null {
  if (!isReportDay(from) || !isReportDay(to)) return 'missing'
  if (to < from) return 'ends_before'
  return to > lastReportDay(from) ? 'too_long' : null
}

const formats = new Map<string, Intl.DateTimeFormat>()
function format(locale: string, name: 'days' | 'month' | 'tick'): Intl.DateTimeFormat {
  const key = `${locale} ${name}`
  let found = formats.get(key)
  if (!found) {
    // The short Arabic form is digits only, as in formatDate().
    const month = locale.startsWith('ar') ? 'long' : 'short'
    found = new Intl.DateTimeFormat(intlLocale(locale), { ...(name === 'month' ? {} : { day: 'numeric' }), month, ...(name === 'tick' ? {} : { year: 'numeric' }), numberingSystem: 'latn', calendar: 'gregory', timeZone: 'UTC' })
    formats.set(key, found)
  }
  return found
}

/** `5 – 11 Dec 2026`, `28 Nov – 4 Dec 2026`, and one day as itself. */
export const formatDays = ({ from, to }: Days, locale: string): string => format(locale, 'days').formatRange(at(from), at(to))

/** `Dec 2026` */
export const formatMonth = (day: string, locale: string): string => format(locale, 'month').format(at(day))

/** A month or week of a report by name; one the period cuts off by the days that are in it. */
export const formatBucket = (bucket: Days & { is_partial: boolean }, interval: ReportInterval, locale: string): string =>
  interval === 'month' && !bucket.is_partial ? formatMonth(bucket.from, locale) : formatDays(bucket, locale)

/** The short name under a column of a chart. A week goes without its year, which would not fit; the list has it. */
export const bucketTick = (bucket: Days, interval: ReportInterval, locale: string): string => (interval === 'month' ? formatMonth(bucket.from, locale) : format(locale, 'tick').format(at(bucket.from)))
