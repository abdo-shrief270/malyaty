// Days as the pages of this subject name them: without the year where nobody needs it.

const DAYS_WITHOUT_YEAR = 300
const style = (locale: string, day: Intl.DateTimeFormatOptions): Intl.DateTimeFormat => new Intl.DateTimeFormat(intlLocale(locale), { ...day, numberingSystem: 'latn', calendar: 'gregory', timeZone: 'UTC' })

/** `15 Jan` or, in a sentence, `15 January`; with the year when it is far away. Arabic has only the long name. */
export function forecastDay(day: string, today: string, locale: string, length: 'short' | 'long' = 'short'): string {
  const isFar = Math.abs(daysBetween(today, day)) > DAYS_WITHOUT_YEAR
  return style(locale, { day: 'numeric', month: locale.startsWith('ar') ? 'long' : length, ...(isFar ? { year: 'numeric' } : {}) }).format(new Date(`${day}T00:00:00Z`))
}

/** `Thursday, 14 January` */
export const forecastWeekday = (day: string, locale: string): string => style(locale, { weekday: 'long', day: 'numeric', month: 'long' }).format(new Date(`${day}T00:00:00Z`))

/** How many months of GET /forecast reach that day: 1 to 12. */
export function forecastMonthsTo(today: string, day: string): number {
  for (let months = 1; months < 12; months += 1) {
    const [year, month, date] = today.split('-').map(Number) as [number, number, number]
    const last = new Date(Date.UTC(year, month + months, 0)).getUTCDate()
    if (new Date(Date.UTC(year, month - 1 + months, Math.min(date, last))).toISOString().slice(0, 10) >= day) return months
  }
  return 12
}
