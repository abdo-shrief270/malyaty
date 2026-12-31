// What Claude costs, for the panel. Amounts are whole millionths of a US dollar and stay whole numbers until they are text.

const MICROS = 1_000_000

/** `$41.80`. Under ten cents with three decimals, since one message costs about one cent. */
export function formatMicros(micros: number, decimals = micros !== 0 && micros < MICROS / 10 ? 3 : 2): string {
  const step = 10 ** (6 - decimals)
  const rounded = Math.round(micros / step)
  if (micros > 0 && rounded === 0) return `<$${plainMicros(step)}`
  const digits = String(rounded).padStart(decimals + 1, '0')
  const [whole, rest] = [digits.slice(0, digits.length - decimals), digits.slice(digits.length - decimals)]
  return `$${whole.replace(/\B(?=(\d{3})+$)/g, ',')}${rest && `.${rest}`}`
}

/** Without decimals that say nothing, for a setting or an axis: `60`, `62.50`, `0.002`. */
export function plainMicros(micros: number): string {
  const digits = String(micros).padStart(7, '0')
  const rest = digits.slice(-6).replace(/0+$/, '')
  return `${digits.slice(0, -6)}${rest && `.${rest.padEnd(2, '0')}`}`
}

/** Digits of an Arabic keyboard, a `$` and marks between thousands are fine. Null when it is no amount with two decimals at most. */
export function parseDollars(text: string): number | null {
  const plain = text
    .replace(/[٠-٩]/g, (digit) => String(digit.charCodeAt(0) - 0x0660))
    .replace(/[۰-۹]/g, (digit) => String(digit.charCodeAt(0) - 0x06f0))
    .replace('٫', '.')
    .replace(/[\s$,٬]/g, '')
  const found = /^(\d{1,9})(?:\.(\d{1,2}))?$/.exec(plain)
  return found ? Number(found[1]) * MICROS + Number((found[2] ?? '').padEnd(6, '0')) : null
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
