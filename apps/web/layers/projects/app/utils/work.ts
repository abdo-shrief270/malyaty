import type { Money } from '~/types/api'

// Days and minutes of work, for projects, time and invoices alike.

export const MINUTES_OF_DAY = 24 * 60

/** `YYYY-MM-DD` moved by whole days. */
export function addDays(day: string, count: number): string {
  const date = new Date(`${day}T00:00:00Z`)
  date.setUTCDate(date.getUTCDate() + count)
  return date.toISOString().slice(0, 10)
}

/** How many days lie between two plain dates; negative when `to` is earlier. */
export const daysBetween = (from: string, to: string): number => Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86_400_000)

/** The Saturday a week starts on, as the widget `time_week` counts it (time_tracking.yaml). */
export function weekStart(day: string): string {
  const weekday = new Date(`${day}T00:00:00Z`).getUTCDay()
  return addDays(day, -((weekday + 1) % 7))
}

/** How much of the whole is there, in whole percent, for a bar. Never above 100, and never a float of money. */
export function percentOf(part: number, whole: number): number {
  if (whole <= 0 || part <= 0) return 0
  return Math.min(100, Number((BigInt(part) * 100n) / BigInt(whole)))
}

/** An amount without the part behind the point, for a sentence that says "about". */
export function wholeUnits(money: Money): Money {
  const unit = 10 ** currencyExponent(money.currency)
  const rest = Math.abs(money.amount) % unit
  const whole = Math.abs(money.amount) - rest + (2 * rest >= unit ? unit : 0)
  return { ...money, amount: money.amount < 0 ? -whole : whole }
}

/** Asks for a list again with what is on screen left there until the answer comes, also when none comes. */
export function withQuietReload<T extends { pending: Ref<boolean>; reload: () => Promise<void> }>(list: T) {
  const isQuiet = ref(false)
  async function reloadQuietly(): Promise<void> {
    isQuiet.value = true
    await list.reload()
    isQuiet.value = false
  }
  return { ...list, pending: computed(() => list.pending.value && !isQuiet.value), reloadQuietly }
}
