<script setup lang="ts">
import type { AdminAuditEntry, AdminModulesResult, AdminPlan, AdminSection, AdminUser, AdminWorkspace } from '#layers/admin/app/types/admin'
import type { ApiData, ApiPage } from '~/types/api'

// The start page of the panel, made only of what the endpoints of the other pages answer: how many workspaces are
// open and on which plan, and the newest users, workspaces and changes. Usage dashboards are a later work package.
const { t } = useI18n()
const localePath = useLocalePath()
const session = useSession()
const access = useAdminAccess()
const api = useAdminApi()
const labels = useAdminLabels()

useHead({ title: () => t('admin.nav.overview') })

const has = (section: AdminSection): boolean => access.session.value?.sections.includes(section) ?? false
function only<T>(section: AdminSection, load: () => Promise<T>) {
  return useLoad(load, { immediate: has(section) })
}

const modules = only('modules', () => api.get<AdminModulesResult>('/modules'))
const plans = only('plans', async () => (await api.get<ApiData<AdminPlan[]>>('/plans')).data)
const users = only('users', async () => (await api.get<ApiPage<AdminUser>>('/users', { query: { limit: 5 } })).data)
const workspaces = only('workspaces', async () => (await api.get<ApiPage<AdminWorkspace>>('/workspaces', { query: { limit: 5 } })).data)
const entries = only('audit_log', async () => (await api.get<ApiPage<AdminAuditEntry>>('/audit-log', { query: { limit: 5 } })).data)
</script>

<template>
  <div class="flex flex-col gap-[22px]">
    <UiPageHeader :title="t('admin.nav.overview')" :caption="t('dashboard.greeting', { name: session.user.value?.name ?? '' })" class="!mb-0" />

    <section v-if="has('modules')" :aria-label="t('admin.overview.figures')">
      <UiAsync :pending="modules.pending.value" :error="modules.error.value" skeleton="tiles" :skeleton-count="2" @retry="modules.reload()">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4" data-testid="figures">
          <UiStatTile :label="t('admin.overview.open_workspaces')" :value="labels.count(modules.data.value?.meta.workspaces ?? 0)" />
          <UiStatTile :label="t('admin.overview.modules')" :value="labels.count(modules.data.value?.data.length ?? 0)" />
        </div>
      </UiAsync>
    </section>

    <div class="grid items-start gap-[22px] xl:grid-cols-2">
      <UiCard v-if="has('users')" :title="t('admin.overview.newest_users')">
        <template #action><UiButton variant="link" class="-mx-1 -mt-2.5" :to="localePath('/admin/users')">{{ t('admin.see_all') }}</UiButton></template>
        <UiAsync :pending="users.pending.value" :error="users.error.value" :empty="!users.data.value?.length" :empty-message="t('admin.users.empty')" @retry="users.reload()">
          <UiList data-testid="newest-users">
            <UiListRow v-for="user in users.data.value ?? []" :key="user.id">
              <template #title><AdminPerson :user="user" /></template>
              <template #end><span class="text-caption text-muted">{{ labels.day(user.created_at) }}</span></template>
            </UiListRow>
          </UiList>
        </UiAsync>
      </UiCard>

      <UiCard v-if="has('workspaces')" :title="t('admin.overview.newest_workspaces')">
        <template #action><UiButton variant="link" class="-mx-1 -mt-2.5" :to="localePath('/admin/workspaces')">{{ t('admin.see_all') }}</UiButton></template>
        <UiAsync :pending="workspaces.pending.value" :error="workspaces.error.value" :empty="!workspaces.data.value?.length" :empty-message="t('admin.workspaces.empty')" @retry="workspaces.reload()">
          <UiList data-testid="newest-workspaces">
            <UiListRow v-for="workspace in workspaces.data.value ?? []" :key="workspace.id">
              <template #title>
                <NuxtLink :to="localePath(`/admin/workspaces/${workspace.id}`)" class="text-primary hover:text-primary-strong hover:underline"><bdi>{{ workspace.name }}</bdi></NuxtLink>
              </template>
              <template #caption>{{ t(`workspaces.types.${workspace.type}`) }} · <bdi>{{ workspace.owner.name }}</bdi></template>
              <template #end><span class="text-caption text-muted">{{ labels.day(workspace.created_at) }}</span></template>
            </UiListRow>
          </UiList>
        </UiAsync>
      </UiCard>

      <UiCard v-if="has('plans')" :title="t('admin.overview.plans')">
        <template #action><UiButton variant="link" class="-mx-1 -mt-2.5" :to="localePath('/admin/plans')">{{ t('admin.see_all') }}</UiButton></template>
        <UiAsync :pending="plans.pending.value" :error="plans.error.value" :empty="!plans.data.value?.length" :empty-message="t('admin.plans.empty')" @retry="plans.reload()">
          <UiList data-testid="workspaces-per-plan">
            <UiListRow v-for="plan in plans.data.value ?? []" :key="plan.id">
              <template #title>
                <NuxtLink :to="localePath(`/admin/plans/${plan.id}`)" class="text-primary hover:text-primary-strong hover:underline"><bdi>{{ plan.name }}</bdi></NuxtLink>
              </template>
              <template #end><span class="text-body tabular-nums text-ink">{{ t('admin.plans.workspaces_count', { count: labels.count(plan.workspaces_count) }) }}</span></template>
            </UiListRow>
          </UiList>
        </UiAsync>
      </UiCard>

      <UiCard v-if="has('audit_log')" :title="t('admin.overview.latest_changes')">
        <template #action><UiButton variant="link" class="-mx-1 -mt-2.5" :to="localePath('/admin/audit-log')">{{ t('admin.see_all') }}</UiButton></template>
        <UiAsync :pending="entries.pending.value" :error="entries.error.value" :empty="!entries.data.value?.length" :empty-message="t('admin.audit.empty')" @retry="entries.reload()">
          <AdminAuditList :entries="entries.data.value ?? []" short />
        </UiAsync>
      </UiCard>
    </div>
  </div>
</template>
