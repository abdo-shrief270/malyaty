import type { AdminAuditEntry } from '#layers/admin/app/types/admin'

export interface AuditDetail {
  key: string
  text: string
}

type Pair = { old: unknown; new: unknown }

const isRecord = (value: unknown): value is Record<string, unknown> => value !== null && typeof value === 'object' && !Array.isArray(value)
const isPair = (value: unknown): value is Pair => isRecord(value) && 'old' in value && 'new' in value

/**
 * The `changes` of an audit entry as short sentences. The API sends a summary per action (admin.yaml, `changes`):
 * known keys get words, ids that only link records are left out, and a key this version does not know is still shown
 * as it came, so nothing that was recorded goes missing on screen.
 */
export function useAuditDetails() {
  const { t, te } = useI18n()
  const labels = useAdminLabels()
  const { failedTask } = useTaskNames()
  const pageName = useAnnouncementPageName()

  const yesNo = (value: unknown): string => t(value ? 'admin.yes' : 'admin.no')
  const modules = (value: unknown): string => {
    const keys = Array.isArray(value) ? value.map(String) : []
    if (keys.includes('*')) return t('admin.plans.all_modules_short')
    return keys.length ? labels.moduleNames(keys) : t('admin.plans.no_modules')
  }
  const plain = (value: unknown): string => (value === null || value === undefined ? t('admin.audit.nothing') : typeof value === 'object' ? JSON.stringify(value) : String(value))

  const isolated = (value: unknown): string => isolate(plain(value))
  const moment = (value: unknown): string => (typeof value === 'string' ? labels.when(value) : t('admin.audit.nothing'))

  const formats: Record<string, (value: unknown, entry: AdminAuditEntry) => string> = {
    name: (value) => isolate(plain(value)),
    plan: (value) => isolate(plain(value)),
    is_default: yesNo,
    modules,
    module: (value) => labels.moduleName(String(value)),
    changed: modules,
    device: (value) => isolate(plain(value)),
    platform: (value) => (te(`devices.platforms.${String(value)}`) ? t(`devices.platforms.${String(value)}`) : plain(value)),
    devices: (value) => labels.count(Number(value)),
    minutes: (value) => labels.count(Number(value)),
    started_at: moment,
    expires_at: moment,
    paused_at: moment,
    starts_at: moment,
    ends_at: moment,
    status: (value) => (te(`admin.audit.message_status.${String(value)}`) ? t(`admin.audit.message_status.${String(value)}`) : plain(value)),
    is_public: yesNo,
    emailed: yesNo,
    // Only that it changed is kept, not what it says.
    admin_note: () => t('admin.audit.note_changed'),
    is_enabled: yesNo,
    is_published: yesNo,
    removed: yesNo,
    metric: (value) => labels.metricName(String(value)),
    amount: (value, { changes }) => isolate(labels.limitValue(String(changes.metric), Number(value))),
    until: (value) => (typeof value === 'string' ? labels.day(value) : t('admin.audit.no_end')),
    count: (value) => labels.count(Number(value)),
    task: (value) => failedTask(String(value)),
    opens: (value) => (typeof value === 'string' ? (pageName(value) ?? `\u2066${value}\u2069`) : t('admin.audit.nothing')),
    audience: (value) => (te(`admin.audit.audiences.${String(value)}`) ? t(`admin.audit.audiences.${String(value)}`) : plain(value)),
    monthly_limit_micros: (value) => (typeof value === 'number' ? labels.dollars(value, { short: true }) : t('usage.unlimited')),
    ended: (value) => (te(`admin.audit.ended.${String(value)}`) ? t(`admin.audit.ended.${String(value)}`) : plain(value)),
  }

  function limits(value: unknown): AuditDetail[] {
    const before = isPair(value) ? (isRecord(value.old) ? value.old : {}) : null
    const after = isPair(value) ? value.new : value
    if (!isRecord(after)) return []
    const limit = (metric: string, from: Record<string, unknown>): string => labels.limitText(metric, typeof from[metric] === 'number' ? from[metric] : null)
    return Object.keys(after)
      .filter((metric) => !before || (before[metric] ?? null) !== (after[metric] ?? null))
      .map((metric) => {
        const name = labels.metricName(metric)
        return {
          key: `limits.${metric}`,
          text: before
            ? t('admin.audit.changed_from', { name, old: isolate(limit(metric, before)), new: isolate(limit(metric, after)) })
            : t('admin.audit.value', { name, value: isolate(limit(metric, after)) }),
        }
      })
  }

  return (entry: AdminAuditEntry): AuditDetail[] => {
    const details: AuditDetail[] = []
    for (const [key, value] of Object.entries(entry.changes)) {
      // The id of the impersonation record: of no use to a reader.
      if (key === 'impersonation') continue
      // Something new that was left empty.
      if (isPair(value) && value.old === null && value.new === null) continue
      // "Changed" is in the summary already.
      if (key === 'removed' && !value) continue
      // One switch that changed one module says it once.
      if (key === 'changed' && Array.isArray(value) && value.length === 1 && value[0] === entry.changes.module) continue
      if (key === 'limits') {
        details.push(...limits(value))
        continue
      }
      // What was typed in each language; a language that is not there kept the standard sentence.
      if (key === 'message' && typeof value === 'object') {
        const typed = Object.entries(value ?? {})
        details.push(...(typed.length ? typed.map(([language, text]) => ({ key: `message.${language}`, text: t('admin.audit.value', { name: t(`admin.audit.fields.message_${language === 'ar' ? 'ar' : 'en'}`), value: isolated(text) }) })) : [{ key: 'message', text: t('admin.audit.standard_message') }]))
        continue
      }
      const name = te(`admin.audit.fields.${key}`) ? t(`admin.audit.fields.${key}`) : key
      const format = formats[key] ?? isolated
      // Something new was nothing else before.
      const isNew = isPair(value) && value.old === null && entry.action.endsWith('.created')
      details.push({
        key,
        text: isNew ? t('admin.audit.value', { name, value: format(value.new, entry) }) : isPair(value) ? t('admin.audit.changed_from', { name, old: format(value.old, entry), new: format(value.new, entry) }) : t('admin.audit.value', { name, value: format(value, entry) }),
      })
    }
    return details
  }
}
