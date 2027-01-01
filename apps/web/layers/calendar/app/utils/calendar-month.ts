/** How far ahead somebody can turn the pages: what is planned is known for about a year. */
export const CALENDAR_MONTHS_AHEAD = 12

export interface CalendarCell {
  day: string
  isInside: boolean
}

/** The weeks of a month, each from Saturday to Friday, with the days of the months beside it. */
export function calendarWeeks(month: string): CalendarCell[][] {
  const { from, to } = budgetMonthDays(month)
  const weeks: CalendarCell[][] = []
  for (let start = weekStart(from); start <= to; start = addDays(start, 7)) {
    weeks.push(Array.from({ length: 7 }, (_, index) => addDays(start, index)).map((day) => ({ day, isInside: day >= from && day <= to })))
  }
  return weeks
}
