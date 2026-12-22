<script setup lang="ts">
import type { UsageResult, UsageRow } from '~/types/api'

// Usage against the limits of the plan (GET /usage, needs `entitlements.view`): one row per metric with how much
// is used, the limit (or "no limit") and the day the count starts again.
const { t, locale } = useI18n()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const labels = useLabels()

useHead({ title: () => t('settings.sections.usage') })

const canView = computed(() => can('entitlements.view'))
const usage = useLoad(async () => (canView.value ? await api.get<UsageResult>('/usage') : null))

// Sizes read as sizes; everything else is a count.
const amount = (row: UsageRow, value: number): string => (row.metric.endsWith('_bytes') ? formatBytes(value, locale.value) : formatCount(value, locale.value))
const percent = (row: UsageRow): number => (row.limit && row.limit > 0 ? Math.min(100, Math.round((row.used / row.limit) * 100)) : 0)
const full = (row: UsageRow): boolean => row.limit !== null && row.used >= row.limit
</script>

<template>
  <SettingsNoAccess v-if="!canView" />
  <UiCard v-else :title="t('settings.sections.usage')" :description="usage.data.value ? t('usage.plan', { plan: usage.data.value.meta.plan.name }) : undefined">
    <UiAsync :pending="usage.pending.value" :error="usage.error.value" :empty="!usage.data.value?.data.length" :empty-message="t('usage.empty')" @retry="usage.reload()">
      <ul class="divide-y divide-line" data-testid="usage">
        <li v-for="row in usage.data.value?.data ?? []" :key="row.metric" class="flex flex-col gap-2 py-4" :data-metric="row.metric">
          <div class="flex flex-wrap items-baseline justify-between gap-x-4">
            <p class="text-row text-ink">{{ labels.metricName(row.metric) }}</p>
            <!-- <bdi>: "150 م.ب" reads right to left and "150 MB" left to right, whatever is around them. -->
            <p class="flex gap-1.5 text-body tabular-nums text-ink">
              <bdi class="font-bold">{{ amount(row, row.used) }}</bdi>
              <template v-if="row.limit !== null">
                <span>{{ t('usage.of') }}</span>
                <bdi>{{ amount(row, row.limit) }}</bdi>
              </template>
              <span v-else class="text-muted">· {{ t('usage.unlimited') }}</span>
            </p>
          </div>
          <div
            v-if="row.limit !== null"
            role="progressbar"
            class="h-2 overflow-hidden rounded-full bg-line"
            :aria-label="labels.metricName(row.metric)"
            aria-valuemin="0"
            :aria-valuemax="row.limit"
            :aria-valuenow="Math.min(row.used, row.limit)"
          >
            <div class="h-full rounded-full" :class="full(row) ? 'bg-attention' : 'bg-primary'" :style="{ width: `${percent(row)}%` }" />
          </div>
          <p class="text-caption text-muted">
            <UiStatus v-if="full(row)" kind="attention">{{ t('usage.reached') }}</UiStatus>
            <template v-if="row.resets_on">{{ full(row) ? ' · ' : '' }}{{ t('usage.resets_on', { date: formatDate(row.resets_on, locale) }) }}</template>
          </p>
        </li>
      </ul>
    </UiAsync>
  </UiCard>
</template>
