<script setup lang="ts">
import type { Activity, ApiPage } from '~/types/api'

// The activity log of the workspace (GET /activity, needs `tenancy.manage`), newest first, with "show more".
const { t, locale } = useI18n()
const api = useWorkspaceApi()
const workspaces = useWorkspaces()
const { can } = useCapabilities()
const labels = useLabels()

useHead({ title: () => t('settings.sections.activity') })

const canView = computed(() => can('tenancy.manage'))
const activity = useCursorList<Activity>((cursor) =>
  canView.value ? api.get<ApiPage<Activity>>('/activity', { query: { cursor, limit: 25 } }) : Promise.resolve({ data: [], meta: { next_cursor: null } }),
)

const columns = computed(() => [
  { key: 'when', label: t('activity.columns.when') },
  { key: 'who', label: t('activity.columns.who') },
  { key: 'what', label: t('activity.columns.what') },
])
// Timestamps are UTC; the log reads in the workspace's timezone, like its business dates.
const when = (entry: Activity): string => formatDateTime(entry.created_at, locale.value, workspaces.current.value?.timezone)
// Nobody is named either when a member paid an amount owed from a private account.
const who = (entry: Activity): string =>
  entry.user ? (entry.user.name ?? t('activity.someone')) : t(/^(due|scheduled_item)\./.test(entry.action) ? 'activity.unnamed' : 'activity.system')
</script>

<template>
  <SettingsNoAccess v-if="!canView" />
  <UiCard v-else :title="t('settings.sections.activity')" :description="t('activity.text')">
    <UiAsync :pending="activity.pending.value" :error="activity.error.value" :empty="!activity.items.value.length" :empty-message="t('activity.empty')" @retry="activity.reload()">
      <UiTable :columns="columns" :rows="activity.items.value" :row-key="(entry) => entry.id" :caption="t('settings.sections.activity')" data-testid="activity">
        <template #cell-when="{ row }"><span class="tabular-nums text-muted">{{ when(row) }}</span></template>
        <template #cell-who="{ row }">
          {{ who(row) }}
          <span v-if="row.via_support" class="ms-1 inline-block rounded-full bg-primary-soft px-2 text-caption font-semibold text-primary-strong" data-testid="via-support">{{ t('activity.via_support') }}</span>
        </template>
        <template #cell-what="{ row }">{{ labels.activityName(row.action) }}</template>
      </UiTable>
      <UiLoadMore :has-more="activity.hasMore.value" :loading="activity.loadingMore.value" :error="activity.moreError.value" @more="activity.loadMore()" />
    </UiAsync>
  </UiCard>
</template>
