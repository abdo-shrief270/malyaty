<script setup lang="ts">
import type { AssetRemindersWidgetData } from '../types/cost-centers'

// The dashboard widget `asset_reminders`: what comes first of all cars and other things.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { counted } = useWorkText()

const widget = useRecord(async () => {
  const { widgets } = await api.get<{ widgets: { key: string; data: AssetRemindersWidgetData | null }[] }>('/dashboard', { query: { keys: 'asset_reminders' } })
  const data = widgets[0]?.data
  if (!data) throw new Error('The dashboard has no data for this widget.')
  return data
})
const shown = computed(() => widget.data.value?.reminders ?? [])
const more = computed(() => (widget.data.value?.count ?? 0) - shown.value.length)
</script>

<template>
  <UiCard :title="t('cost_centers.reminder.title')" data-testid="asset-reminders-widget">
    <template #action>
      <NuxtLink :to="localePath('/app/assets')" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-assets">{{ t('work.see_all') }}</NuxtLink>
    </template>
    <UiAsync :pending="widget.pending.value" :error="widget.error.value" :empty="!shown.length" :empty-message="t('cost_centers.widget.empty')" @retry="widget.load()">
      <UiList>
        <AssetReminderRow v-for="reminder in shown" :key="reminder.id" :reminder="reminder" :to="localePath(`/app/assets/${reminder.cost_center.id}`)" />
      </UiList>
      <p v-if="more > 0" class="pt-2 text-caption text-muted" data-testid="more-reminders">{{ counted('cost_centers.widget.more', more) }}</p>
    </UiAsync>
  </UiCard>
</template>
