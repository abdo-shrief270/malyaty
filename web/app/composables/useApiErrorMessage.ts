/**
 * Turns a failed API call into one sentence for the person looking at the screen.
 *
 * The API already answers in the request language (`error.message`), so that is the default. Codes that need more
 * than the API's sentence get their own text here: the ones that carry details worth showing (which permissions,
 * which modules, how long to wait) and the ones the web app raises itself (no network).
 */
export function useApiErrorMessage() {
  const { t, te, locale } = useI18n()
  const labels = useLabels()

  const strings = (value: unknown): string[] => (Array.isArray(value) ? value.map(String) : [])

  return (error: unknown): string => {
    if (!isApiError(error)) return t('errors.unknown')

    switch (error.code) {
      case 'rate_limited': {
        if (!error.retryAfter) return t('errors.codes.rate_limited')
        const wait = new Intl.NumberFormat(locale.value, { style: 'unit', unit: 'second', unitDisplay: 'long', numberingSystem: 'latn' }).format(error.retryAfter)
        return t('errors.codes.rate_limited_wait', { wait })
      }
      case 'quota_exceeded': {
        const metric = labels.metricName(String(error.details.metric ?? ''))
        const date = formatDate(typeof error.details.resets_on === 'string' ? error.details.resets_on : null, locale.value)
        return date ? t('errors.codes.quota_exceeded_resets', { metric, date }) : t('errors.codes.quota_exceeded', { metric })
      }
      case 'cannot_grant_more': {
        const permissions = strings(error.details.permissions).map(labels.permissionName)
        return permissions.length
          ? t('errors.codes.cannot_grant_more_list', { permissions: labels.list(permissions) })
          : t('errors.codes.cannot_grant_more')
      }
      case 'module_required': {
        const dependants = strings(error.details.dependants).map(labels.moduleName)
        return dependants.length
          ? t('errors.codes.module_required_list', { modules: labels.list(dependants) })
          : t('errors.codes.module_required')
      }
      case 'module_unavailable': {
        const key = `errors.codes.module_unavailable_${String(error.details.reason ?? '')}`
        return te(key) ? t(key) : t('errors.codes.module_unavailable')
      }
    }

    const key = `errors.codes.${error.code}`
    if (te(key)) return t(key)
    if (error.message) return error.message
    return t(error.status === 0 || error.status >= 500 ? 'errors.server' : 'errors.unknown')
  }
}
