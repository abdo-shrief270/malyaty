/** The time zone the numbers of the panel are counted in (`product.defaults.timezone` in the API). */
export const PLATFORM_TIME_ZONE = 'Africa/Cairo'

/** The day it is there, as `YYYY-MM-DD`. */
export function platformDay(at: Date = new Date()): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: PLATFORM_TIME_ZONE }).format(at)
}
