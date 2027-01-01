<script setup lang="ts">
import type { AdminUsage } from '#layers/admin/app/types/admin'

// The usage of a workspace against what it may use: its plan and what was given on top of it, one row per metric. A limit of
// 0 means that it gets none, null that it is not limited. With `editable` what was given can be changed and taken back, but
// not while `busy`.
defineProps<{ rows: AdminUsage[]; editable?: boolean; busy?: boolean }>()
defineEmits<{ change: [metric: string]; take: [row: AdminUsage] }>()

const { t } = useI18n()
const labels = useAdminLabels()
const access = useAdminAccess()

const percent = (row: AdminUsage): number => (row.limit ? Math.min(100, Math.round((row.used / row.limit) * 100)) : 0)
const full = (row: AdminUsage): boolean => !!row.limit && row.used >= row.limit
const near = (row: AdminUsage): boolean => !!row.limit && !full(row) && row.used >= row.limit * NEAR_LIMIT

/** `100 from the plan and 150 you gave, until 31 January` */
function given(row: AdminUsage): string {
  const { amount, until, given_by: admin } = row.allowance!
  const who = !admin ? 'somebody' : admin.id === access.session.value?.user.id ? 'you' : 'other'
  const sum = t(`admin.workspaces.give.from_${who}`, { plan: isolate(labels.limitValue(row.metric, row.plan_limit ?? 0)), amount: isolate(labels.limitValue(row.metric, amount)), name: isolate(admin?.name) })
  return t(until ? 'admin.workspaces.give.sum_until' : 'admin.workspaces.give.sum_open', { sum, date: labels.day(until) })
}
</script>

<template>
  <ul class="divide-y divide-line" data-testid="usage">
    <li v-for="row in rows" :key="row.metric" class="flex flex-col gap-2 py-4" :data-metric="row.metric">
      <div class="flex flex-wrap items-baseline justify-between gap-x-4">
        <p class="text-row text-ink">{{ labels.metricName(row.metric) }}</p>
        <p class="flex gap-1.5 text-body tabular-nums text-ink">
          <bdi class="font-bold">{{ labels.metricValue(row.metric, row.used) }}</bdi>
          <template v-if="row.limit">
            <span>{{ t('usage.of') }}</span>
            <bdi>{{ labels.limitValue(row.metric, row.limit) }}</bdi>
          </template>
          <span v-else class="text-muted">· {{ row.limit === null ? t('usage.unlimited') : t('admin.limits.not_in_plan') }}</span>
        </p>
      </div>
      <div
        v-if="row.limit"
        role="progressbar"
        class="h-2 overflow-hidden rounded-full bg-line"
        :aria-label="labels.metricName(row.metric)"
        aria-valuemin="0"
        :aria-valuemax="row.limit"
        :aria-valuenow="Math.min(row.used, row.limit)"
      >
        <div class="h-full rounded-full" :class="full(row) || near(row) ? 'bg-attention' : 'bg-primary'" :style="{ width: `${percent(row)}%` }" />
      </div>
      <p v-if="full(row) || near(row) || row.resets_on" class="text-caption text-muted">
        <UiStatus v-if="full(row) || near(row)" kind="attention">{{ full(row) ? t('usage.reached') : t('admin.workspaces.near_limit') }}</UiStatus>
        <template v-if="row.resets_on">{{ full(row) || near(row) ? ' · ' : '' }}{{ t('usage.resets_on', { date: labels.day(row.resets_on) }) }}</template>
      </p>
      <div v-if="row.allowance" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1" data-testid="given">
        <div class="min-w-0 flex-1 basis-60 text-caption text-muted">
          <p class="text-ink">{{ given(row) }}</p>
          <p class="break-words">{{ t('admin.workspaces.give.reason') }}: <bdi>{{ row.allowance.reason }}</bdi></p>
        </div>
        <div v-if="editable" class="flex flex-wrap gap-2">
          <UiButton variant="secondary" size="sm" class="bg-ground!" :disabled="busy" :data-testid="`change-${row.metric}`" @click="$emit('change', row.metric)">{{ t('admin.workspaces.give.change') }}<span class="sr-only">: {{ labels.metricName(row.metric) }}</span></UiButton>
          <UiButton variant="secondary" size="sm" class="bg-ground!" :disabled="busy" :data-testid="`take-${row.metric}`" @click="$emit('take', row)">{{ t('admin.workspaces.give.take') }}<span class="sr-only">: {{ labels.metricName(row.metric) }}</span></UiButton>
        </div>
      </div>
    </li>
  </ul>
</template>
