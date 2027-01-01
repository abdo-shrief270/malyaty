// Small display helpers. Western digits in both languages (docs/06-design-system.md section 5), so every Intl
// format pins `numberingSystem: 'latn'`; dates are Gregorian (docs/01-architecture.md section 18).

export const intlLocale = (locale: string): string => (locale.startsWith('ar') ? 'ar-EG' : 'en-GB')

// `28 Dec 2026` and `28 ديسمبر 2026`: the short Arabic form is digits only and easy to misread inside a sentence.
const dateStyle = (locale: string): 'medium' | 'long' => (locale.startsWith('ar') ? 'long' : 'medium')

/** An ISO 8601 UTC timestamp as a date and time in the viewer's timezone (or the one given). */
export function formatDateTime(iso: string | null | undefined, locale: string, timeZone?: string): string {
  if (!iso) return ''
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return ''
  return new Intl.DateTimeFormat(intlLocale(locale), {
    dateStyle: dateStyle(locale),
    timeStyle: 'short',
    numberingSystem: 'latn',
    calendar: 'gregory',
    timeZone,
  }).format(date)
}

/** A business date (`YYYY-MM-DD`) or a timestamp as a date. A plain date is not shifted by any timezone. */
export function formatDate(value: string | null | undefined, locale: string, timeZone?: string): string {
  if (!value) return ''
  const plain = /^\d{4}-\d{2}-\d{2}$/.test(value)
  const date = new Date(plain ? `${value}T00:00:00Z` : value)
  if (Number.isNaN(date.getTime())) return ''
  return new Intl.DateTimeFormat(intlLocale(locale), {
    dateStyle: dateStyle(locale),
    numberingSystem: 'latn',
    calendar: 'gregory',
    timeZone: plain ? 'UTC' : timeZone,
  }).format(date)
}

/** A whole number with grouping: `12,400`. */
export function formatCount(value: number, locale: string): string {
  return new Intl.NumberFormat(intlLocale(locale), { numberingSystem: 'latn', maximumFractionDigits: 0 }).format(value)
}

/** A size in bytes in the largest unit that keeps it readable: `1.5 GB`. Rounded; never use it to show a setting. */
export function formatBytes(bytes: number, locale: string): string {
  const units = ['byte', 'kilobyte', 'megabyte', 'gigabyte', 'terabyte'] as const
  let value = Math.max(0, bytes)
  // None at all is said in the unit of a small file: nobody counts in bytes.
  let unit = value === 0 ? 2 : 0
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024
    unit += 1
  }
  return new Intl.NumberFormat(intlLocale(locale), {
    style: 'unit',
    unit: units[unit],
    unitDisplay: 'short',
    numberingSystem: 'latn',
    maximumFractionDigits: unit === 0 ? 0 : 1,
  }).format(value)
}

/** `m:ss`, or `h:mm:ss` from an hour up, for a countdown. Never negative. */
export function formatDuration(totalSeconds: number): string {
  const seconds = Math.max(0, Math.floor(totalSeconds))
  const h = Math.floor(seconds / 3600)
  const m = Math.floor((seconds % 3600) / 60)
  const s = seconds % 60
  const two = (n: number): string => String(n).padStart(2, '0')
  return h > 0 ? `${h}:${two(m)}:${two(s)}` : `${m}:${two(s)}`
}

/** The first letter of a name, for an avatar tile. */
export function initial(name: string | null | undefined): string {
  const first = [...(name ?? '').trim()][0]
  return first ? first.toLocaleUpperCase() : '?'
}
