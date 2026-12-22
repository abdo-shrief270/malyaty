<script setup lang="ts">
import type { AdminPlan, AdminPlanInput, AdminPlanOptions } from '#layers/admin/app/types/admin'
import type { ApiData } from '~/types/api'

// A new plan (POST /admin/plans). The form is built from GET /admin/plan-options.
const { t } = useI18n()
const localePath = useLocalePath()
const api = useAdminApi()
const toasts = useToasts()
const action = useAdminAction()

useHead({ title: () => t('admin.plans.new') })

const options = useLoad(async () => (await api.get<ApiData<AdminPlanOptions>>('/plan-options')).data)

async function create(input: AdminPlanInput): Promise<void> {
  const { ok } = await action.run(() => api.post<ApiData<AdminPlan>>('/plans', input))
  if (!ok) return
  toasts.success(t('admin.plans.created', { name: isolate(input.name) }))
  await navigateTo(localePath('/admin/plans'))
}
</script>

<template>
  <div>
    <AdminBackLink :to="localePath('/admin/plans')" :label="t('admin.nav.plans')" />
    <UiPageHeader :title="t('admin.plans.new')" />
    <UiAsync :pending="options.pending.value" :error="options.error.value" skeleton="form" :skeleton-count="5" @retry="options.reload()">
      <AdminPlanForm v-if="options.data.value" :options="options.data.value" :pending="action.pending.value" :error="action.error.value" :field-errors="action.fieldErrors.value" @save="create" />
    </UiAsync>
  </div>
</template>
