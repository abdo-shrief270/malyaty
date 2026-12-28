<script setup lang="ts">
import type { AdminModulesResult } from '#layers/admin/app/types/admin'

// Every feature module with how many workspaces have it on (GET /admin/modules). The switch for one workspace is on
// that workspace's page, and which plans include a module is set on the plan.
const { t } = useI18n()
const api = useAdminApi()
const labels = useAdminLabels()

useHead({ title: () => t('admin.nav.modules') })

const modules = useLoad(() => api.get<AdminModulesResult>('/modules'))
const rows = computed(() => modules.data.value?.data ?? [])
const total = computed(() => modules.data.value?.meta.workspaces ?? 0)

const columns = computed(() => [
  { key: 'module', label: t('admin.modules.columns.module') },
  { key: 'enabled', label: t('admin.modules.columns.enabled') },
  { key: 'plans', label: t('admin.nav.plans') },
  { key: 'types', label: t('admin.modules.columns.types') },
])
</script>

<template>
  <div>
    <UiPageHeader :title="t('admin.nav.modules')" />
    <UiCard :aria-label="t('admin.nav.modules')">
      <p class="mb-3 text-body text-muted">{{ t('admin.modules.text') }}</p>
      <UiAsync :pending="modules.pending.value" :error="modules.error.value" :empty="!rows.length" :empty-message="t('admin.modules.empty')" @retry="modules.reload()">
        <UiTable :columns="columns" :rows="rows" :row-key="(module) => module.key" :caption="t('admin.nav.modules')" data-testid="modules">
          <template #cell-module="{ row }">
            <span class="inline-flex flex-col max-md:items-end max-md:text-end">
              <span class="font-semibold">{{ labels.moduleName(row.key) }}</span>
              <span class="text-caption text-muted"><span class="ltr-run">{{ row.key }}</span></span>
              <span v-if="row.requires.length" class="text-caption text-muted">{{ t('features.requires', { modules: labels.moduleNames(row.requires) }) }}</span>
              <span v-if="row.required_by.length" class="text-caption text-muted">{{ t('features.required_by', { modules: labels.moduleNames(row.required_by) }) }}</span>
            </span>
          </template>
          <template #cell-enabled="{ row }">
            <span class="inline-flex flex-col tabular-nums max-md:items-end max-md:text-end">
              {{ t('admin.modules.enabled_of', { count: labels.count(row.workspaces_enabled), total: labels.count(total) }) }}
              <UiStatus v-if="row.core">{{ t('features.state.core') }}</UiStatus>
            </span>
          </template>
          <template #cell-plans="{ row }">
            <span v-if="row.plans.length">{{ labels.list(row.plans.map(isolate)) }}</span>
            <span v-else class="text-muted">{{ t('admin.modules.no_plan') }}</span>
          </template>
          <template #cell-types="{ row }">{{ labels.workspaceTypes(row.workspace_types) }}</template>
        </UiTable>
      </UiAsync>
    </UiCard>
  </div>
</template>
