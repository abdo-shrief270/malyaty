<script setup lang="ts">
import type { AdminAuditEntry, AuditSubjectType } from '#layers/admin/app/types/admin'

// Entries of the audit log as readable rows: what was done to whom, by whom and when, and what changed.
defineProps<{ entries: AdminAuditEntry[]; /** Only what, whom and when, for the overview. */ short?: boolean }>()

const { t } = useI18n()
const labels = useAdminLabels()
const details = useAuditDetails()

const session = useSession()
const { linkTo } = useAdminSections()

/** The page of what was changed, when it has one and is still there. */
function pageOf(entry: AdminAuditEntry): string | null {
  if (!entry.subject || entry.action.endsWith('.deleted')) return null
  const { type, id } = entry.subject
  const pages: Record<AuditSubjectType, () => string | null> = {
    user: () => linkTo('users', `/${id}`),
    workspace: () => linkTo('workspaces', `/${id}`),
    plan: () => linkTo('plans', `/${id}`),
    feedback: () => linkTo('feedback', `/${id}`),
    module: () => linkTo('modules'),
    announcement: () => linkTo('announcements'),
  }
  // A kind that came after this version has no page here.
  return pages[type]?.() ?? null
}
const isMe = (entry: AdminAuditEntry): boolean => entry.admin?.id === session.user.value?.id
const label = (entry: AdminAuditEntry): string => (entry.subject?.type === 'module' ? labels.moduleName(entry.subject.id) : (entry.subject?.label ?? entry.subject?.id ?? ''))
</script>

<template>
  <ul class="divide-y divide-line" data-testid="audit-entries">
    <li v-for="entry in entries" :key="entry.id" class="flex flex-col gap-1 py-4" :data-action="entry.action">
      <p class="text-row break-words text-ink">
        {{ entry.summary }}<template v-if="entry.subject">
          ·
          <bdi v-if="!pageOf(entry)">{{ label(entry) }}</bdi>
          <NuxtLink v-else :to="pageOf(entry)!" class="text-primary hover:text-primary-strong hover:underline"><bdi>{{ label(entry) }}</bdi></NuxtLink>
        </template>
      </p>
      <p v-if="short" class="text-caption text-muted">
        <template v-if="isMe(entry)">{{ t('admin.you') }}</template><bdi v-else-if="entry.admin">{{ entry.admin.name }}</bdi><template v-else>{{ t('admin.audit.console') }}</template>
        · <time :datetime="entry.created_at" class="tabular-nums">{{ labels.recent(entry.created_at) }}</time>
      </p>
      <p v-else class="text-caption text-muted">
        <time :datetime="entry.created_at" class="tabular-nums">{{ labels.when(entry.created_at) }}</time>
        · <bdi v-if="entry.admin">{{ entry.admin.name }}</bdi><template v-else>{{ t('admin.audit.console') }}</template>
      </p>
      <ul v-if="!short && details(entry).length" class="text-caption text-ink">
        <li v-for="detail in details(entry)" :key="detail.key" class="break-words" :data-detail="detail.key">{{ detail.text }}</li>
      </ul>
      <details v-if="!short && (entry.ip || entry.user_agent)" class="group text-caption text-muted">
        <summary class="inline-flex min-h-8 cursor-pointer list-none items-center gap-1 rounded-nav font-semibold hover:text-ink">
          {{ t('admin.audit.origin') }}
          <UiIcon name="chevron-down" :size="16" class="transition-transform group-open:rotate-180 motion-reduce:transition-none" />
        </summary>
        <p v-if="entry.ip">{{ t('admin.audit.ip') }} <span class="ltr-run">{{ entry.ip }}</span></p>
        <p v-if="entry.user_agent" class="break-words">{{ t('admin.audit.browser') }} <span class="ltr-run">{{ entry.user_agent }}</span></p>
      </details>
    </li>
  </ul>
</template>
