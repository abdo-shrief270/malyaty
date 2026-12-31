<script setup lang="ts">
import type { AdminFeedback, AdminFeedbackSummary, FeedbackStatus } from '../../../types/feedback'
import type { ApiData, ApiPage } from '~/types/api'

// What people wrote to us (GET /admin/feedback), with search, filters and order in the address.
const { t } = useI18n()
const api = useAdminApi()
const labels = useAdminLabels()

useHead({ title: () => t('feedback.admin.title') })

const { filters, active, reset } = useQueryFilters(['search', 'status', 'kind', 'sort'])
const sorts = ['-created_at', 'created_at', '-votes'] as const
const status = computed(() => oneOf(filters.status, FEEDBACK_STATUSES))

const query = computed(() => ({
  search: filters.search.slice(0, 100),
  filter: { status: status.value, kind: oneOf(filters.kind, FEEDBACK_KINDS) },
  sort: oneOf(filters.sort, sorts),
}))
const list = useCursorList<AdminFeedback>((cursor) => api.get<ApiPage<AdminFeedback>>('/feedback', { query: { ...query.value, cursor, limit: 25 } }), {
  watch: [() => JSON.stringify(query.value)],
})

// The numbers on the chips. Without them the chips still work.
const summary = useLoad(async () => (await api.get<ApiData<AdminFeedbackSummary>>('/feedback/summary')).data)
function chipLabel(value: FeedbackStatus): string {
  const count = summary.data.value?.counts[value]
  const name = t(`feedback.admin.status.${value}`)
  return count === undefined ? name : `${name} ${labels.count(count)}`
}

const kindOptions = computed(() => [{ value: '', label: t('feedback.admin.all_kinds') }, ...FEEDBACK_KINDS.map((value) => ({ value, label: t(`feedback.admin.kinds.${value}`) }))])
const sortOptions = computed(() => sorts.map((value) => ({ value: value === '-created_at' ? '' : value, label: t(`feedback.admin.sorts.${value.replace('-', 'desc_')}`) })))
</script>

<template>
  <div>
    <UiPageHeader :title="t('feedback.admin.title')" :caption="t('feedback.admin.text')" />
    <div class="mb-[22px] flex flex-col gap-4" data-testid="filters">
      <div role="group" :aria-label="t('feedback.admin.status_label')" class="flex flex-wrap gap-2">
        <CategoryFilterChip v-for="value in FEEDBACK_STATUSES" :key="value" :label="chipLabel(value)" :pressed="status === value" :data-chip="value" @click="filters.status = value" />
        <CategoryFilterChip :label="t('admin.filters.all')" :pressed="!status" data-chip="all" @click="filters.status = ''" />
      </div>
      <div class="grid gap-4 md:grid-cols-[3fr_2fr_2fr]">
        <AdminSearch v-model="filters.search" :label="t('feedback.admin.search')" />
        <UiSelect v-model="filters.kind" :label="t('feedback.admin.kind')" name="kind" :options="kindOptions" />
        <UiSelect v-model="filters.sort" :label="t('admin.sorts.label')" name="sort" :options="sortOptions" />
      </div>
    </div>

    <UiCard :aria-label="t('feedback.admin.title')">
      <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length" :skeleton-count="6" @retry="list.reload()">
        <template #empty>
          <div class="flex flex-col items-start gap-3" data-testid="empty-state">
            <p class="text-body text-muted">{{ active ? t('admin.filters.no_match') : t('feedback.admin.empty') }}</p>
            <UiButton v-if="active" variant="secondary" size="sm" data-testid="clear-filters" @click="reset">{{ t('admin.filters.clear') }}</UiButton>
          </div>
        </template>
        <ul class="divide-y divide-line" data-testid="messages">
          <AdminFeedbackRow v-for="item in list.items.value" :key="item.id" :item="item" />
        </ul>
        <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="list.loadMore()" />
      </UiAsync>
    </UiCard>
  </div>
</template>
