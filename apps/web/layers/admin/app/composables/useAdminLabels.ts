import type { WorkspaceType } from '~/types/api'

/**
 * Words and values the panel shows in more than one place. Metrics and modules are named by the shell's labels, so
 * a feature layer that names its module is understood here too; a key without a name is shown as it is.
 */
export function useAdminLabels() {
  const { t, locale } = useI18n()
  const labels = useLabels()

  const isSize = (metric: string): boolean => metric.endsWith('_bytes')

  /** `1.5 GB` for storage, `12,400` for everything that is counted. */
  const metricValue = (metric: string, value: number): string => (isSize(metric) ? formatBytes(value, locale.value) : formatCount(value, locale.value))

  /** A limit is a setting, so it is never rounded: 1.25 GB must not read like 1.3 GB. */
  function exactSize(bytes: number): string {
    const { text, unit } = splitSize(bytes)
    return new Intl.NumberFormat(intlLocale(locale.value), { style: 'unit', unit, unitDisplay: 'short', numberingSystem: 'latn', maximumFractionDigits: 2 }).format(Number(text))
  }
  const limitValue = (metric: string, value: number): string => (isSize(metric) ? exactSize(value) : formatCount(value, locale.value))

  /** A limit in words: the value, "None" for 0 and "no limit" for null, which are opposites. */
  const limitText = (metric: string, limit: number | null): string =>
    limit === null ? t('usage.unlimited') : limit === 0 ? t('admin.limits.none') : limitValue(metric, limit)

  const moduleNames = (keys: string[]): string => labels.list(keys.map(labels.moduleName))
  const workspaceTypes = (types: WorkspaceType[]): string => labels.list(types.map((type) => t(`workspaces.types.${type}`)))

  function name(type: 'language' | 'region' | 'currency', code: string): string {
    try {
      return new Intl.DisplayNames([locale.value], { type }).of(code) ?? code
    } catch {
      return code
    }
  }

  const when = (iso: string | null | undefined): string => formatDateTime(iso, locale.value)
  const day = (iso: string | null | undefined): string => formatDate(iso, locale.value)
  const count = (value: number): string => formatCount(value, locale.value)

  /** 61 as `61%`. */
  const percent = (value: number): string => new Intl.NumberFormat(intlLocale(locale.value), { style: 'percent', numberingSystem: 'latn', maximumFractionDigits: 0 }).format(value / 100)

  /** What Claude costs: millionths of a US dollar as `$41.80`, and a limit, which is a whole number as a rule, as `$60`. */
  function dollars(micros: number, { short = false } = {}): string {
    const amount = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD', trailingZeroDisplay: short ? 'stripIfInteger' : 'auto' }).format(micros / 1_000_000)
    // Left to right, also in an Arabic sentence.
    return `\u2066${amount}\u2069`
  }

  /** The text for this many: the messages `<key>.one`, `two`, `few`, `many` and `other`, which each language uses as it needs. */
  function plural(key: string, value: number, values: Record<string, string> = {}): string {
    const form = new Intl.PluralRules(locale.value).select(value)
    return t(`${key}.${form === 'zero' ? 'other' : form}`, { ...values, count: count(value) })
  }

  const inWords = (options: Intl.DateTimeFormatOptions, date: Date): string => new Intl.DateTimeFormat(intlLocale(locale.value), { numberingSystem: 'latn', calendar: 'gregory', ...options }).format(date)

  /** `today`, `yesterday`, `4 Dec`, and `4 Dec 2025` in another year. Both are plain dates. */
  function nearDay(date: string, today: string): string {
    const [then, now] = [new Date(`${date}T00:00:00Z`), new Date(`${today}T00:00:00Z`)]
    const ago = Math.round((now.getTime() - then.getTime()) / 86_400_000)
    if (ago === 0 || ago === 1) return new Intl.RelativeTimeFormat(locale.value, { numeric: 'auto' }).format(-ago, 'day')
    return inWords({ day: 'numeric', month: shortMonth.value, year: date.slice(0, 4) === today.slice(0, 4) ? undefined : 'numeric', timeZone: 'UTC' }, then)
  }
  // The short Arabic month is the long one.
  const shortMonth = computed(() => (locale.value === 'ar' ? 'long' : 'short'))

  /** A day of the panel's numbers (`YYYY-MM-DD`), which are days of the platform. */
  const recentDay = (date: string): string => nearDay(date, platformDay())
  /** The same for an axis or a table: always the date. */
  const dayMonth = (date: string): string => inWords({ day: 'numeric', month: shortMonth.value, timeZone: 'UTC' }, new Date(`${date}T00:00:00Z`))
  /** A moment in the viewer's zone: `today, 18:05`. */
  function recent(iso: string): string {
    const [then, now] = [new Date(iso), new Date()]
    const plain = (date: Date): string => new Intl.DateTimeFormat('en-CA').format(date)
    return t('admin.day_time', { day: nearDay(plain(then), plain(now)), time: inWords({ timeStyle: 'short' }, then) })
  }
  /** `Thursday, 31 December`: today, as the panel counts it. */
  const today = (): string => inWords({ weekday: 'long', day: 'numeric', month: 'long', timeZone: PLATFORM_TIME_ZONE }, new Date())

  return {
    ...labels,
    isSize,
    metricValue,
    limitValue,
    limitText,
    moduleNames,
    workspaceTypes,
    language: (code: string) => t(`languages.${code}`),
    country: (code: string) => name('region', code),
    currency: (code: string) => name('currency', code),
    when,
    day,
    count,
    percent,
    dollars,
    plural,
    recent,
    recentDay,
    dayMonth,
    today,
  }
}
