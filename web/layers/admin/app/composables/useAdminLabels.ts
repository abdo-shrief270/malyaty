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
  }
}
