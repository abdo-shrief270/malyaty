<script setup lang="ts">
import type { TimeWeekData } from '../types/time'

// The dashboard widget `time_week`: the hours of this week, and how many are on no invoice yet.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { duration } = useWorkText()

const week = useRecord(async () => {
  const { widgets } = await api.get<{ widgets: { key: string; data: TimeWeekData | null }[] }>('/dashboard', { query: { keys: 'time_week' } })
  const data = widgets[0]?.data
  if (!data) throw new Error('The dashboard has no data for this widget.')
  return data
})
</script>

<template>
  <UiCard data-testid="time-widget">
    <UiAsync :pending="week.pending.value" :error="week.error.value" skeleton="text" @retry="week.load()">
      <template v-if="week.data.value">
        <h2 class="text-caption font-normal text-muted">{{ t('time.widget.title') }}</h2>
        <p class="text-stat text-ink lg:text-stat-lg">
          <NuxtLink :to="localePath('/app/time')" class="touch-area hover:text-primary" data-testid="time-widget-link">{{ duration(week.data.value.minutes) }}</NuxtLink>
        </p>
        <p v-if="can('invoicing.view') && week.data.value.not_invoiced_minutes" class="mt-1 text-caption text-muted" data-testid="time-widget-open">{{ t('time.widget.not_invoiced', { time: duration(week.data.value.not_invoiced_minutes) }) }}</p>
      </template>
    </UiAsync>
  </UiCard>
</template>
