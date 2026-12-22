<script setup lang="ts">
import type { AdminPlan } from '#layers/admin/app/types/admin'
import type { ApiData } from '~/types/api'

// Every plan (GET /admin/plans) with what it includes and how many open workspaces are on it.
const { t } = useI18n()
const localePath = useLocalePath()
const api = useAdminApi()
const labels = useAdminLabels()

useHead({ title: () => t('admin.nav.plans') })

const plans = useLoad(async () => (await api.get<ApiData<AdminPlan[]>>('/plans')).data)
</script>

<template>
  <div>
    <UiPageHeader :title="t('admin.nav.plans')">
      <template #actions><UiButton icon="plus" :to="localePath('/admin/plans/new')" data-testid="new-plan">{{ t('admin.plans.new') }}</UiButton></template>
    </UiPageHeader>
    <UiAsync :pending="plans.pending.value" :error="plans.error.value" skeleton="card" :empty="!plans.data.value?.length" @retry="plans.reload()">
      <template #empty><UiEmptyState :message="t('admin.plans.empty')" :action-label="t('admin.plans.new')" :action-to="localePath('/admin/plans/new')" /></template>
      <div class="grid items-start gap-[22px] md:grid-cols-2 xl:grid-cols-3" data-testid="plans">
        <UiCard v-for="plan in plans.data.value ?? []" :key="plan.id" :data-plan="plan.key" :aria-label="plan.name">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <h2 class="text-section break-words text-ink"><bdi>{{ plan.name }}</bdi></h2>
              <p class="text-caption text-muted"><span class="ltr-run">{{ plan.key }}</span></p>
            </div>
            <UiStatus v-if="plan.is_default" kind="positive" class="shrink-0 pt-1">{{ t('admin.plans.default') }}</UiStatus>
          </div>
          <dl class="my-4 divide-y divide-line">
            <div class="flex justify-between gap-4 py-2">
              <dt class="text-body text-muted">{{ t('admin.nav.workspaces') }}</dt>
              <dd class="text-body font-semibold tabular-nums"><NuxtLink :to="localePath({ path: '/admin/workspaces', query: { plan_id: plan.id, closed: 'false' } })" class="text-primary hover:text-primary-strong hover:underline" :aria-label="t('admin.plans.workspaces_count', { count: labels.count(plan.workspaces_count) })">{{ labels.count(plan.workspaces_count) }}</NuxtLink></dd>
            </div>
            <div class="flex justify-between gap-4 py-2">
              <dt class="text-body text-muted">{{ t('admin.nav.modules') }}</dt>
              <dd class="text-body text-end text-ink">{{ plan.all_modules ? t('admin.plans.all_modules_short') : plan.modules.length ? labels.moduleNames(plan.modules) : t('admin.plans.no_modules') }}</dd>
            </div>
            <div v-for="(limit, metric) in plan.limits" :key="metric" class="flex justify-between gap-4 py-2" :data-metric="metric">
              <dt class="text-body text-muted">{{ labels.metricName(String(metric)) }}</dt>
              <dd class="text-body shrink-0 text-end tabular-nums text-ink"><bdi>{{ labels.limitText(String(metric), limit) }}</bdi></dd>
            </div>
          </dl>
          <UiButton variant="secondary" size="sm" :to="localePath(`/admin/plans/${plan.id}`)" :data-testid="`edit-${plan.key}`">{{ t('common.edit') }}<span class="sr-only"> {{ plan.name }}</span></UiButton>
        </UiCard>
      </div>
    </UiAsync>
  </div>
</template>
