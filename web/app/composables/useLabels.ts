import type { PermissionAction } from '~/types/api'

/**
 * Names for keys the API sends without a label. They only name things: which modules, permissions and metrics
 * exist is always what the API answered. A key without a translation is shown as it is.
 *
 * A feature layer names its module by adding `modules.<key>.name` and `modules.<key>.description` to its own
 * i18n files.
 */
export function useLabels() {
  const { t, te, locale } = useI18n()

  const orKey = (i18nKey: string, fallback: string): string => (te(i18nKey) ? t(i18nKey) : fallback)

  const moduleName = (key: string): string => orKey(`modules.${key}.name`, key)
  const moduleDescription = (key: string): string => orKey(`modules.${key}.description`, '')
  const actionName = (action: PermissionAction | string): string => orKey(`permissions.actions.${action}`, action)
  const metricName = (metric: string): string => orKey(`usage.metrics.${metric}`, metric)
  const activityName = (action: string): string => orKey(`activity.actions.${action}`, action)

  /** `tenancy.manage` as "Workspace and members: manage". */
  function permissionName(key: string): string {
    const at = key.lastIndexOf('.')
    if (at === -1) return key
    return t('permissions.label', { module: moduleName(key.slice(0, at)), action: actionName(key.slice(at + 1)) })
  }

  /** "A, B and C" in the language of the page. */
  function list(items: string[]): string {
    return new Intl.ListFormat(locale.value, { style: 'long', type: 'conjunction' }).format(items)
  }

  return { moduleName, moduleDescription, actionName, metricName, activityName, permissionName, list }
}
