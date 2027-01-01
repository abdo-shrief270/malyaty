<script setup lang="ts">
import type { AdminPlan, AdminWorkspaceRow } from '#layers/admin/app/types/admin'
import type { ApiData, ApiPage } from '~/types/api'

// Every workspace (GET /admin/workspaces), with search, filters and order in the address, so a plan can link to the
// workspaces on it.
const { t } = useI18n()
const localePath = useLocalePath()
const api = useAdminApi()
const labels = useAdminLabels()

useHead({ title: () => t('admin.nav.workspaces') })

const { filters, active, reset } = useQueryFilters(['search', 'type', 'closed', 'plan_id', 'near_limit', 'sort'])
const types = ['personal', 'business'] as const
const flags = ['true', 'false'] as const
const sorts = ['-created_at', 'created_at', 'name', '-name'] as const

const query = computed(() => ({
  search: filters.search.slice(0, 100),
  filter: { type: oneOf(filters.type, types), closed: oneOf(filters.closed, flags), plan_id: filters.plan_id, near_limit: oneOf(filters.near_limit, ['true'] as const) },
  sort: oneOf(filters.sort, sorts),
}))
const workspaces = useCursorList<AdminWorkspaceRow>((cursor) => api.get<ApiPage<AdminWorkspaceRow>>('/workspaces', { query: { ...query.value, cursor, limit: 25 } }), {
  watch: [() => JSON.stringify(query.value)],
})
// The choices of the plan filter. Without them the list works all the same.
const plans = useLoad(async () => (await api.get<ApiData<AdminPlan[]>>('/plans')).data)

const typeOptions = computed(() => [{ value: '', label: t('admin.filters.all') }, ...types.map((value) => ({ value, label: t(`workspaces.types.${value}`) }))])
const closedOptions = computed(() => [{ value: '', label: t('admin.filters.all') }, { value: 'false', label: t('admin.workspaces.status.open') }, { value: 'true', label: t('admin.workspaces.status.closed') }])
const limitOptions = computed(() => [{ value: '', label: t('admin.filters.all') }, { value: 'true', label: t('admin.workspaces.filters.near_limit_true') }])
const planOptions = computed(() => [{ value: '', label: t('admin.filters.all') }, ...withCurrent((plans.data.value ?? []).map((plan) => ({ value: plan.id, label: plan.name })), filters.plan_id)])
const sortOptions = computed(() => sorts.map((value) => ({ value: value === '-created_at' ? '' : value, label: t(`admin.sorts.${value.replace('-', 'desc_')}`) })))

const columns = computed(() => [
  { key: 'name', label: t('admin.workspaces.columns.name') },
  { key: 'owner', label: t('admin.workspaces.columns.owner') },
  { key: 'plan', label: t('admin.workspaces.columns.plan') },
  { key: 'members', label: t('admin.workspaces.columns.members') },
  { key: 'status', label: t('members.columns.status') },
  { key: 'created', label: t('admin.workspaces.columns.created') },
])
</script>

<template>
  <div>
    <UiPageHeader :title="t('admin.nav.workspaces')" />
    <div class="mb-[22px] grid grid-cols-2 gap-4 lg:grid-cols-5" data-testid="filters">
      <AdminSearch v-model="filters.search" class="col-span-2 lg:col-span-5" :label="t('admin.workspaces.search')" />
      <UiSelect v-model="filters.type" :label="t('workspaces.fields.type')" name="type" :options="typeOptions" />
      <UiSelect v-model="filters.closed" :label="t('members.columns.status')" name="closed" :options="closedOptions" />
      <UiSelect v-model="filters.plan_id" :label="t('admin.workspaces.columns.plan')" name="plan_id" :options="planOptions" />
      <UiSelect v-model="filters.near_limit" :label="t('admin.workspaces.filters.near_limit')" name="near_limit" :options="limitOptions" />
      <UiSelect v-model="filters.sort" :label="t('admin.sorts.label')" name="sort" :options="sortOptions" />
    </div>

    <UiCard :aria-label="t('admin.nav.workspaces')">
      <UiAsync :pending="workspaces.pending.value" :error="workspaces.error.value" :empty="!workspaces.items.value.length" :skeleton-count="6" @retry="workspaces.reload()">
        <template #empty>
          <div class="flex flex-col items-start gap-3" data-testid="empty-state">
            <p class="text-body text-muted">{{ active ? t('admin.filters.no_match') : t('admin.workspaces.empty') }}</p>
            <UiButton v-if="active" variant="secondary" size="sm" data-testid="clear-filters" @click="reset">{{ t('admin.filters.clear') }}</UiButton>
          </div>
        </template>
        <UiTable :columns="columns" :rows="workspaces.items.value" :row-key="(workspace) => workspace.id" :caption="t('admin.nav.workspaces')" data-testid="workspaces">
          <template #cell-name="{ row }">
            <span class="inline-flex flex-col max-md:items-end max-md:text-end">
              <NuxtLink :to="localePath(`/admin/workspaces/${row.id}`)" class="font-semibold text-primary hover:text-primary-strong hover:underline" :data-workspace-id="row.id"><bdi>{{ row.name }}</bdi></NuxtLink>
              <span class="text-caption text-muted">{{ t(`workspaces.types.${row.type}`) }}</span>
              <UiStatus v-if="row.near_limits?.length" kind="attention" class="text-caption" data-testid="near-limits">{{ t('admin.workspaces.near_limits', { metrics: labels.list(row.near_limits.map(labels.metricName)) }) }}</UiStatus>
            </span>
          </template>
          <template #cell-owner="{ row }"><AdminPerson :user="row.owner" class="max-md:items-end max-md:text-end" /></template>
          <template #cell-plan="{ row }"><bdi>{{ row.plan.name }}</bdi></template>
          <template #cell-members="{ row }"><span class="tabular-nums">{{ labels.count(row.members_count) }}</span></template>
          <template #cell-status="{ row }"><UiStatus :kind="row.closed ? 'danger' : 'positive'">{{ row.closed ? t('admin.workspaces.status.closed') : t('admin.workspaces.status.open') }}</UiStatus></template>
          <template #cell-created="{ row }"><span class="tabular-nums text-muted">{{ labels.day(row.created_at) }}</span></template>
        </UiTable>
        <UiLoadMore :has-more="workspaces.hasMore.value" :loading="workspaces.loadingMore.value" :error="workspaces.moreError.value" @more="workspaces.loadMore()" />
      </UiAsync>
    </UiCard>
  </div>
</template>
