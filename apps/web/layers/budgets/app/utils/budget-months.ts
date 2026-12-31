// The months of a plan (`2027-01`), counted in UTC like every plain day, so that no timezone moves them.

/** How far ahead the API lets somebody plan. */
export const BUDGET_MONTHS_AHEAD = 12

export const isBudgetMonth = (month: string): boolean => /^\d{4}-(0[1-9]|1[0-2])$/.test(month) && month >= '1900-01'

/** The month a day is in. */
export const budgetMonthOf = (day: string): string => day.slice(0, 7)

export function addBudgetMonths(month: string, count: number): string {
  const [year, at] = month.split('-').map(Number) as [number, number]
  return new Date(Date.UTC(year, at - 1 + count, 1)).toISOString().slice(0, 7)
}

/** Its first and last day. */
export function budgetMonthDays(month: string): { from: string; to: string } {
  const [year, at] = month.split('-').map(Number) as [number, number]
  return { from: `${month}-01`, to: new Date(Date.UTC(year, at, 0)).toISOString().slice(0, 10) }
}

/** `January 2027` */
export const budgetMonthName = (month: string, locale: string): string =>
  new Intl.DateTimeFormat(intlLocale(locale), { month: 'long', year: 'numeric', numberingSystem: 'latn', calendar: 'gregory', timeZone: 'UTC' }).format(new Date(`${month}-01T00:00:00Z`))
