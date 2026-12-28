<script setup lang="ts">
import type { AdminUser } from '#layers/admin/app/types/admin'
import type { ApiPage } from '~/types/api'

// Every user (GET /admin/users), with search, filters and order in the address.
const { t } = useI18n()
const localePath = useLocalePath()
const api = useAdminApi()
const labels = useAdminLabels()

useHead({ title: () => t('admin.nav.users') })

const { filters, active, reset } = useQueryFilters(['search', 'suspended', 'verified', 'super_admin', 'sort'])
const flags = ['true', 'false'] as const
const sorts = ['-created_at', 'created_at', 'name', '-name', 'email', '-email'] as const

const query = computed(() => ({
  search: filters.search.slice(0, 100),
  filter: { suspended: oneOf(filters.suspended, flags), verified: oneOf(filters.verified, flags), super_admin: oneOf(filters.super_admin, flags) },
  sort: oneOf(filters.sort, sorts),
}))
const users = useCursorList<AdminUser>((cursor) => api.get<ApiPage<AdminUser>>('/users', { query: { ...query.value, cursor, limit: 25 } }), {
  watch: [() => JSON.stringify(query.value)],
})

const flagOptions = (name: 'suspended' | 'verified' | 'super_admin') => [
  { value: '', label: t('admin.filters.all') },
  ...flags.map((value) => ({ value, label: t(`admin.users.filters.${name}_${value}`) })),
]
const sortOptions = computed(() => sorts.map((value) => ({ value: value === '-created_at' ? '' : value, label: t(`admin.sorts.${value.replace('-', 'desc_')}`) })))

const columns = computed(() => [
  { key: 'user', label: t('admin.users.columns.user') },
  { key: 'status', label: t('admin.users.columns.status') },
  { key: 'two_factor', label: t('security.two_factor.title') },
  { key: 'created', label: t('admin.users.columns.created') },
])
</script>

<template>
  <div>
    <UiPageHeader :title="t('admin.nav.users')" />
    <div class="mb-[22px] grid grid-cols-2 gap-4 lg:grid-cols-4" data-testid="filters">
      <AdminSearch v-model="filters.search" class="col-span-2 lg:col-span-4" :label="t('admin.users.search')" />
      <UiSelect v-model="filters.suspended" :label="t('admin.users.filters.suspended')" name="suspended" :options="flagOptions('suspended')" />
      <UiSelect v-model="filters.verified" :label="t('admin.users.filters.verified')" name="verified" :options="flagOptions('verified')" />
      <UiSelect v-model="filters.super_admin" :label="t('admin.users.filters.super_admin')" name="super_admin" :options="flagOptions('super_admin')" />
      <UiSelect v-model="filters.sort" :label="t('admin.sorts.label')" name="sort" :options="sortOptions" />
    </div>

    <UiCard :aria-label="t('admin.nav.users')">
      <UiAsync :pending="users.pending.value" :error="users.error.value" :empty="!users.items.value.length" :skeleton-count="6" @retry="users.reload()">
        <template #empty>
          <div class="flex flex-col items-start gap-3" data-testid="empty-state">
            <p class="text-body text-muted">{{ active ? t('admin.filters.no_match') : t('admin.users.empty') }}</p>
            <UiButton v-if="active" variant="secondary" size="sm" data-testid="clear-filters" @click="reset">{{ t('admin.filters.clear') }}</UiButton>
          </div>
        </template>
        <UiTable :columns="columns" :rows="users.items.value" :row-key="(user) => user.id" :caption="t('admin.nav.users')" data-testid="users">
          <template #cell-user="{ row }">
            <span class="inline-flex min-w-0 flex-col max-md:items-end max-md:text-end">
              <NuxtLink :to="localePath(`/admin/users/${row.id}`)" class="font-semibold break-words text-primary hover:text-primary-strong hover:underline" :data-user-id="row.id"><bdi>{{ row.name }}</bdi></NuxtLink>
              <span class="text-caption break-all text-muted"><span class="ltr-run">{{ row.email }}</span></span>
            </span>
          </template>
          <template #cell-status="{ row }"><AdminUserStatus :user="row" /></template>
          <template #cell-two_factor="{ row }"><UiStatus :kind="row.two_factor_enabled ? 'positive' : 'neutral'">{{ row.two_factor_enabled ? t('security.two_factor.on') : t('security.two_factor.off') }}</UiStatus></template>
          <template #cell-created="{ row }"><span class="tabular-nums text-muted">{{ labels.day(row.created_at) }}</span></template>
        </UiTable>
        <UiLoadMore :has-more="users.hasMore.value" :loading="users.loadingMore.value" :error="users.moreError.value" @more="users.loadMore()" />
      </UiAsync>
    </UiCard>
  </div>
</template>
