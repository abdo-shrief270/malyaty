<script setup lang="ts">
import type { NetWorthWidgetData } from '../types/holdings'

// The dashboard widget `net_worth`: all somebody owns less what they owe, and where it went in a year.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { changed, goldNames } = useHoldingText()

const widget = useRecord(async () => {
  const { widgets } = await api.get<{ widgets: { key: string; data: NetWorthWidgetData | null }[] }>('/dashboard', { query: { keys: 'net_worth' } })
  const data = widgets[0]?.data
  if (!data) throw new Error('The dashboard has no data for this widget.')
  return data
})
const isNothing = computed(() => !widget.data.value?.assets.amount && !widget.data.value?.liabilities.amount && !widget.data.value?.without_price.length)
</script>

<template>
  <UiCard :title="t('worth.title')" data-testid="net-worth-widget">
    <template #action>
      <NuxtLink :to="localePath('/app/worth')" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-worth">{{ t('work.see_all') }}</NuxtLink>
    </template>
    <UiAsync :pending="widget.pending.value" :error="widget.error.value" :empty="isNothing" :empty-message="t('worth.widget_empty')" skeleton="card" @retry="widget.load()">
      <div v-if="widget.data.value" class="flex flex-col gap-3">
        <div>
          <p class="text-caption text-muted">{{ t('worth.net') }}</p>
          <p class="text-stat-lg text-ink"><UiMoney v-bind="widget.data.value.net" class="max-w-full flex-wrap" /></p>
          <p v-if="changed(widget.data.value.change)" class="text-caption text-muted">{{ changed(widget.data.value.change) }}</p>
        </div>
        <WorthChart v-if="widget.data.value.points.length > 1" plain label="" :points="widget.data.value.points.map((point) => ({ on: point.on, amount: point.net.amount }))" :currency="widget.data.value.net.currency" />
        <p v-if="widget.data.value.missing_currencies.length" class="text-caption text-muted">{{ t('worth.missing.currency', { currencies: widget.data.value.missing_currencies.join(t('worth.comma')) }) }}</p>
        <p v-if="widget.data.value.without_price.length" class="text-caption text-muted" data-testid="widget-without-price">{{ t('worth.missing.price', { names: goldNames(widget.data.value.without_price) }) }}</p>
      </div>
    </UiAsync>
  </UiCard>
</template>
