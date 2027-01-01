<script setup lang="ts">
import type { AdminAuditEntry, AdminUser } from '#layers/admin/app/types/admin'
import type { ApiPage } from '~/types/api'

// What super-admins changed (GET /admin/audit-log), newest first, with the filters in the address. The pages of a
// user, a workspace and a plan link here with `subject_type` and `subject_id`.
const { t, te } = useI18n()
const api = useAdminApi()

useHead({ title: () => t('admin.nav.audit_log') })

const { filters, active, reset } = useQueryFilters(['admin_id', 'action', 'subject_type', 'subject_id', 'from', 'to'])
const subjects = ['user', 'workspace', 'plan', 'module', 'feedback', 'announcement'] as const
// The actions the API writes (lang/en/audit.php of its module Admin has them all), under the subject each one starts with. `<subject>.` asks
// for all of them.
const actions = {
  user: ['suspended', 'restored', 'signed_out_everywhere', 'device_revoked', 'note_changed'],
  workspace: ['plan_changed', 'module_enabled', 'module_disabled', 'closed', 'restored', 'allowance_given', 'allowance_removed'],
  plan: ['created', 'updated', 'deleted'],
  module: ['paused', 'resumed'],
  feedback: ['updated', 'answered'],
  ai: ['settings_changed'],
  announcement: ['created', 'updated', 'deleted'],
  system: ['task_retried', 'task_removed'],
  impersonation: ['started', 'stopped'],
  super_admin: ['granted', 'revoked'],
} as const

// The days are the reader's own, like the times in the list; the API gets the exact moments.
function moment(date: string, end: boolean): string | undefined {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) return undefined
  const at = new Date(`${date}T${end ? '23:59:59.999' : '00:00:00.000'}`)
  return Number.isNaN(at.getTime()) ? undefined : at.toISOString()
}

const query = computed(() => ({
  filter: {
    admin_id: filters.admin_id,
    action: filters.action,
    subject_type: oneOf(filters.subject_type, subjects),
    subject_id: filters.subject_id,
    created_at: { from: moment(filters.from, false), to: moment(filters.to, true) },
  },
}))
const entries = useCursorList<AdminAuditEntry>((cursor) => api.get<ApiPage<AdminAuditEntry>>('/audit-log', { query: { ...query.value, cursor, limit: 25 } }), {
  watch: [() => JSON.stringify(query.value)],
})

// Who can be chosen: today's super-admins, and whoever the entries on screen name (a super-admin of the past).
const admins = useLoad(async () => (await api.get<ApiPage<AdminUser>>('/users', { query: { filter: { super_admin: true }, sort: 'name', limit: 100 } })).data)
const adminOptions = computed(() => {
  const known = new Map((admins.data.value ?? []).map((user) => [user.id, user.name]))
  for (const { admin } of entries.items.value) if (admin && !known.has(admin.id)) known.set(admin.id, admin.name)
  return [{ value: '', label: t('admin.filters.all') }, ...withCurrent([...known].map(([value, label]) => ({ value, label })), filters.admin_id)]
})
const actionOptions = computed(() => [
  { value: '', label: t('admin.filters.all') },
  ...withCurrent(
    Object.entries(actions).flatMap(([subject, verbs]) => [
      { value: `${subject}.`, label: t(`admin.audit.actions.${subject}.all`) },
      ...verbs.map((verb) => ({ value: `${subject}.${verb}`, label: t(`admin.audit.actions.${subject}.${verb}`) })),
    ]),
    filters.action,
  ),
])
const subjectOptions = computed(() => [{ value: '', label: t('admin.filters.all') }, ...subjects.map((value) => ({ value, label: t(`admin.audit.subjects.${value}`) }))])

function chooseSubject(type: string): void {
  filters.subject_type = type
  // The one user, workspace or plan the log was limited to is of the kind before.
  filters.subject_id = ''
}

/** The name of the one subject the log is limited to, as the entries call it. */
const subjectLabel = computed(() => entries.items.value.find((entry) => entry.subject?.id === filters.subject_id)?.subject?.label ?? filters.subject_id)
const subjectKind = computed(() => (te(`admin.audit.subjects.${filters.subject_type}`) ? t(`admin.audit.subjects.${filters.subject_type}`) : ''))
</script>

<template>
  <div>
    <UiPageHeader :title="t('admin.nav.audit_log')" />
    <div class="mb-[22px] grid grid-cols-2 gap-4 lg:grid-cols-3 xl:grid-cols-5" data-testid="filters">
      <UiSelect v-model="filters.admin_id" :label="t('admin.audit.filters.admin')" name="admin_id" :options="adminOptions" />
      <UiSelect v-model="filters.action" :label="t('admin.audit.filters.action')" name="action" :options="actionOptions" />
      <UiSelect :model-value="filters.subject_type" :label="t('admin.audit.filters.subject')" name="subject_type" :options="subjectOptions" @update:model-value="chooseSubject" />
      <AdminDateInput v-model="filters.from" :label="t('admin.audit.filters.from')" name="from" :max="filters.to" />
      <AdminDateInput v-model="filters.to" :label="t('admin.audit.filters.to')" name="to" :min="filters.from" />
    </div>

    <p v-if="filters.subject_id" class="mb-3 flex flex-wrap items-center gap-x-3 text-body text-ink" data-testid="one-subject">
      <span>{{ t('admin.audit.only_subject') }} {{ subjectKind }} <bdi class="font-semibold break-all">{{ subjectLabel }}</bdi></span>
      <UiButton variant="link" @click="reset">{{ t('admin.filters.clear') }}</UiButton>
    </p>

    <UiCard :aria-label="t('admin.nav.audit_log')">
      <UiAsync :pending="entries.pending.value" :error="entries.error.value" :empty="!entries.items.value.length" :skeleton-count="6" @retry="entries.reload()">
        <template #empty>
          <div class="flex flex-col items-start gap-3" data-testid="empty-state">
            <p class="text-body text-muted">{{ active ? t('admin.filters.no_match') : t('admin.audit.empty') }}</p>
            <UiButton v-if="active" variant="secondary" size="sm" data-testid="clear-filters" @click="reset">{{ t('admin.filters.clear') }}</UiButton>
          </div>
        </template>
        <AdminAuditList :entries="entries.items.value" />
        <UiLoadMore :has-more="entries.hasMore.value" :loading="entries.loadingMore.value" :error="entries.moreError.value" @more="entries.loadMore()" />
      </UiAsync>
    </UiCard>
  </div>
</template>
