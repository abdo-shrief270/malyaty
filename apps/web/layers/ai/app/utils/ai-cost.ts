// What Claude may cost and when, for its page. Amounts are whole millionths of a US dollar; formatMicros() of the layer `admin`
// makes them text.

const MICROS = 1_000_000

// Direction marks that come along when an amount is copied from a page.
const MARKS = /[\u061C\u200E\u200F\u202A-\u202E\u2066-\u2069]/g

/**
 * Dollars with two decimals at most, in the digits and signs of an Arabic keyboard too, as readNumber() of the layer `currency`
 * reads them. But a comma only stands between groups of three here: `7,5` may be meant as 7.5 or as 75, so it is no amount.
 */
export function parseDollars(text: string): number | null {
  const plain = westernDigits(text.normalize('NFKC').replace(MARKS, '')).replace('٫', '.').replace(/،/g, ',').replace('$', '').trim()
  const found = /^(\d+|[1-9]\d{0,2}([,٬ ])\d{3}(?:\2\d{3})*)(?:\.(\d{1,2}))?$/.exec(plain)
  const whole = found?.[1]!.replace(/\D/g, '') ?? ''
  return found && whole.length <= 9 ? Number(whole) * MICROS + Number((found[3] ?? '').padEnd(6, '0')) : null
}

/** What the API takes as the limit of a month. */
export const AI_LIMIT = { min: MICROS, max: 10_000 * MICROS }

/** Round amounts from 0 to at least `most`, four steps at the most. */
export function costTicks(most: number): number[] {
  const top = Math.max(most, 1000)
  let step = 1
  for (let power = 1; top / step > 4; power *= 10) step = [power, 2 * power, 5 * power].find((candidate) => top / candidate <= 4) ?? 10 * power
  return Array.from({ length: Math.ceil(top / step) + 1 }, (_, index) => index * step)
}

export const FIRST_AI_MONTH = '2026-01'

/** The month it is in Cairo, where the panel's days are counted. */
export function cairoMonth(now = new Date()): string {
  const parts = new Intl.DateTimeFormat('en', { timeZone: 'Africa/Cairo', year: 'numeric', month: '2-digit' }).formatToParts(now)
  const part = (type: string): string => parts.find((item) => item.type === type)!.value
  return `${part('year')}-${part('month')}`
}

export function monthBeside(month: string, step: -1 | 1): string {
  const [year, number] = month.split('-').map(Number) as [number, number]
  const at = year * 12 + number - 1 + step
  return `${Math.floor(at / 12)}-${String((at % 12) + 1).padStart(2, '0')}`
}

export const isAiMonth = (text: string): boolean => /^\d{4}-(0[1-9]|1[0-2])$/.test(text)
export const daysOfMonth = (month: string): number => new Date(Date.UTC(Number(month.slice(0, 4)), Number(month.slice(5)), 0)).getUTCDate()

/** `December 2026`, `1 Dec`. */
export function formatAiDay(day: string, locale: string, options: Intl.DateTimeFormatOptions): string {
  return new Intl.DateTimeFormat(intlLocale(locale), { ...options, numberingSystem: 'latn', calendar: 'gregory', timeZone: 'UTC' }).format(new Date(`${day}T00:00:00Z`))
}
export const formatAiMonth = (month: string, locale: string): string => formatAiDay(`${month}-01`, locale, { month: 'long', year: 'numeric' })
