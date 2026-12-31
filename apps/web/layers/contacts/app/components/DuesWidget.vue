<script setup lang="ts">
import type { DueDirection, OpenDues } from '../types/contacts'

// The dashboard widgets `dues_receivable` and `dues_payable`: what others still owe, or what we owe them, and how much of it
// is late, as a stat tile that leads to those amounts.
const props = defineProps<{ widgetKey: string; size?: string }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const labels = useLabels()

const direction = computed<DueDirection>(() => (props.widgetKey === 'dues_payable' ? 'payable' : 'receivable'))
const dues = useLoad(async () => {
  const { widgets } = await api.get<{ widgets: { key: string; data: OpenDues | null }[] }>('/dashboard', { query: { keys: props.widgetKey } })
  const data = widgets[0]?.data
  if (!data) throw new Error('The dashboard has no data for this widget.')
  return data
})
const missing = computed(() => labels.list((dues.data.value?.unconverted_currencies ?? []).map((code) => currencyInText(code, locale.value))))
/** Nothing of it could be converted, so there is no total. */
const hasTotal = computed(() => !missing.value || !!dues.data.value?.remaining.amount)
const late = computed(() => {
  const data = dues.data.value
  if (!data?.late_count) return ''
  // Of what has no rate only the number is known.
  return data.late.amount ? t('dues.widget.late', { amount: isolate(formatMoney(data.late.amount, data.late.currency, locale.value)) }) : t('dues.widget.late_count', { count: data.late_count })
})
</script>

<template>
  <div v-if="dues.pending.value && !dues.data.value" class="skeleton h-[84px] rounded-tile" role="status" data-testid="loading"><span class="sr-only">{{ t('states.loading') }}</span></div>
  <div v-else-if="!dues.data.value" class="rounded-tile bg-surface px-[18px] py-4"><UiErrorState :message="t('states.error')" @retry="dues.reload()" /></div>
  <NuxtLink v-else :to="localePath({ path: '/app/dues', query: { direction } })" class="block h-full min-h-[84px] rounded-tile bg-surface px-[18px] py-4 hover:bg-line" :data-testid="widgetKey">
    <span class="block text-caption text-muted">{{ t(`dues.widget.${direction}`) }}</span>
    <span v-if="hasTotal" class="flex max-w-full flex-wrap items-baseline gap-x-1.5 text-stat text-ink lg:text-stat-lg">
      <span v-if="dues.data.value.is_converted" class="text-caption">{{ t('dues.totals.about') }}</span>
      <UiMoney v-bind="dues.data.value.remaining" class="max-w-full flex-wrap [&>.ltr-run]:break-all" />
    </span>
    <span v-if="late" class="block text-caption font-semibold text-attention" data-testid="late">{{ late }}</span>
    <span v-if="missing" class="block text-caption text-attention">{{ t(hasTotal ? 'dues.totals.without' : 'dues.totals.no_total', { currencies: missing }) }}</span>
  </NuxtLink>
</template>
