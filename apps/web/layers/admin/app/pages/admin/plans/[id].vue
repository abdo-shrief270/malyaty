<script setup lang="ts">
import type { AdminPlan, AdminPlanInput, AdminPlanOptions } from '#layers/admin/app/types/admin'
import type { ApiData } from '~/types/api'

// One plan: changing it (PATCH /admin/plans/{id}), which reaches its workspaces at once, and deleting it.
const { t } = useI18n()
const route = useRoute()
const localePath = useLocalePath()
const api = useAdminApi()
const labels = useAdminLabels()
const toasts = useToasts()
const save = useAdminAction()
const remove = useAdminAction()

const path = computed(() => `/plans/${encodeURIComponent(String(route.params.id))}`)
const detail = useLoad(
  async () => {
    const [plan, options] = await Promise.all([api.get<ApiData<AdminPlan>>(path.value), api.get<ApiData<AdminPlanOptions>>('/plan-options')])
    return { plan: plan.data, options: options.data }
  },
  { watch: [path] },
)
const plan = computed(() => detail.data.value?.plan)
const name = computed(() => isolate(plan.value?.name))

useHead({ title: () => plan.value?.name ?? t('admin.nav.plans') })

async function update(input: AdminPlanInput): Promise<void> {
  const { ok, value } = await save.run(() => api.patch<ApiData<AdminPlan>>(path.value, input))
  if (!ok || !detail.data.value) return
  detail.data.value = { ...detail.data.value, plan: value.data }
  toasts.success(t('common.saved'))
}

const deleteOpen = ref(false)
function askDelete(): void {
  remove.clear()
  deleteOpen.value = true
}

async function destroy(): Promise<void> {
  const { ok } = await remove.run(() => api.delete(path.value), t('admin.plans.delete.title', { name: name.value }))
  if (!ok) return
  deleteOpen.value = false
  toasts.success(t('admin.plans.delete.done', { name: name.value }))
  await navigateTo(localePath('/admin/plans'))
}
</script>

<template>
  <div>
    <AdminBackLink :to="localePath('/admin/plans')" :label="t('admin.nav.plans')" />
    <UiAsync :pending="detail.pending.value" skeleton="form" :skeleton-count="5">
      <AdminMissing v-if="detail.error.value || !detail.data.value || !plan" :error="detail.error.value" :message="t('admin.plans.missing')" :to="localePath('/admin/plans')" :label="t('admin.nav.plans')" @retry="detail.reload()" />
      <div v-else>
        <UiPageHeader :title="plan.name" />
        <UiNotice v-if="plan.workspaces_count > 0" class="mb-[22px]" data-testid="plan-reach">{{ t('admin.plans.reach', { count: labels.count(plan.workspaces_count) }) }}</UiNotice>

        <AdminPlanForm :key="plan.updated_at ?? plan.id" :plan="plan" :options="detail.data.value.options" :pending="save.pending.value" :error="save.error.value" :field-errors="save.fieldErrors.value" @save="update" />

        <UiCard :title="t('admin.plans.delete.section')" class="mt-[22px]">
          <p v-if="plan.is_default" class="text-body text-muted" data-testid="default-note">{{ t('admin.errors.plan_is_default') }}</p>
          <div v-else class="flex flex-col items-start gap-3">
            <p class="text-body text-muted">{{ t('admin.plans.delete.text') }}</p>
            <UiButton variant="danger" size="sm" data-testid="delete-plan" @click="askDelete">{{ t('admin.plans.delete.action') }}</UiButton>
          </div>
          <UiButton variant="link" class="-ms-1 mt-3" :to="localePath({ path: '/admin/audit-log', query: { subject_type: 'plan', subject_id: plan.id } })">{{ t('admin.audit.of_subject') }}</UiButton>
        </UiCard>

        <UiConfirmDialog
          v-model:open="deleteOpen"
          :title="t('admin.plans.delete.title', { name })"
          :message="t('admin.plans.delete.confirm')"
          :confirm-label="t('admin.plans.delete.action')"
          danger
          :pending="remove.pending.value"
          :error="remove.error.value"
          @confirm="destroy"
        />
      </div>
    </UiAsync>
  </div>
</template>
