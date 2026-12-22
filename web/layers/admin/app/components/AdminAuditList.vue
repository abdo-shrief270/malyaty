<script setup lang="ts">
import type { AdminAuditEntry, AuditSubjectType } from '#layers/admin/app/types/admin'

// Entries of the audit log as readable rows: what was done to whom, by whom and when, and what changed.
defineProps<{ entries: AdminAuditEntry[]; /** Without the address and the browser, for the overview. */ short?: boolean }>()

const { t } = useI18n()
const localePath = useLocalePath()
const labels = useAdminLabels()
const details = useAuditDetails()

const pages: Record<AuditSubjectType, string> = { user: '/admin/users', workspace: '/admin/workspaces', plan: '/admin/plans' }
const label = (entry: AdminAuditEntry): string => entry.subject?.label ?? entry.subject?.id ?? ''
</script>

<template>
  <ul class="divide-y divide-line" data-testid="audit-entries">
    <li v-for="entry in entries" :key="entry.id" class="flex flex-col gap-1 py-4" :data-action="entry.action">
      <p class="text-row break-words text-ink">
        {{ entry.summary }}<template v-if="entry.subject">
          ·
          <!-- A deleted plan has no page to open. -->
          <bdi v-if="entry.action === 'plan.deleted'">{{ label(entry) }}</bdi>
          <NuxtLink v-else :to="localePath(`${pages[entry.subject.type]}/${entry.subject.id}`)" class="text-primary hover:text-primary-strong hover:underline"><bdi>{{ label(entry) }}</bdi></NuxtLink>
        </template>
      </p>
      <p class="text-caption text-muted">
        <time :datetime="entry.created_at" class="tabular-nums">{{ labels.when(entry.created_at) }}</time>
        · <bdi v-if="entry.admin">{{ entry.admin.name }}</bdi><template v-else>{{ t('admin.audit.console') }}</template>
      </p>
      <ul v-if="details(entry).length" class="text-caption text-ink">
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
