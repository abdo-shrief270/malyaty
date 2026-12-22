<script setup lang="ts">
import type { AdminUsage } from '#layers/admin/app/types/admin'

// The usage of a workspace against the limits of its plan, one row per metric. A limit of 0 means that the plan
// gives none of it, null that it is not limited.
defineProps<{ rows: AdminUsage[] }>()

const { t } = useI18n()
const labels = useAdminLabels()

const percent = (row: AdminUsage): number => (row.limit ? Math.min(100, Math.round((row.used / row.limit) * 100)) : 0)
const full = (row: AdminUsage): boolean => row.limit !== null && row.limit > 0 && row.used >= row.limit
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
            <bdi>{{ labels.metricValue(row.metric, row.limit) }}</bdi>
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
        <div class="h-full rounded-full" :class="full(row) ? 'bg-attention' : 'bg-primary'" :style="{ width: `${percent(row)}%` }" />
      </div>
      <p v-if="full(row) || row.resets_on" class="text-caption text-muted">
        <UiStatus v-if="full(row)" kind="attention">{{ t('usage.reached') }}</UiStatus>
        <template v-if="row.resets_on">{{ full(row) ? ' · ' : '' }}{{ t('usage.resets_on', { date: labels.day(row.resets_on) }) }}</template>
      </p>
    </li>
  </ul>
</template>
