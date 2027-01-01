<script setup lang="ts">
import type { NetWorthHistory, NetWorthPoint } from '../types/holdings'

// The net worth of the last twelve months, as a line or as a table.
const api = useWorkspaceApi()
const { t } = useI18n()
const { day, goldNames } = useHoldingText()
const history = useRecord(() => api.get<NetWorthHistory>('/net-worth/history', { query: { months: 12 } }))
defineExpose({ refresh: history.refresh })

const points = computed(() => history.data.value?.data ?? [])
const isTable = ref(false)
const latestFirst = computed(() => [...points.value].reverse())
const line = (index: number) => {
  const point = points.value[index] as NetWorthPoint
  return [
    { text: t('worth.owns'), amount: point.assets },
    { text: t('worth.owes'), amount: point.liabilities },
  ]
}
const columns = computed(() => [
  { key: 'on', label: t('worth.chart.day') },
  ...(['assets', 'liabilities', 'net'] as const).map((key) => ({ key, label: t(`worth.chart.columns.${key}`), align: 'end' as const })),
])
</script>

<template>
  <UiCard :title="t('worth.chart.title')" data-testid="net-worth-history">
    <template v-if="points.length > 1" #action>
      <UiButton variant="link" :aria-pressed="isTable" data-testid="as-table" @click="isTable = !isTable">{{ t(isTable ? 'worth.chart.as_line' : 'worth.chart.as_table') }}</UiButton>
    </template>
    <UiAsync :pending="history.pending.value" :error="history.error.value" :empty="points.length < 2" :empty-message="t('worth.chart.starts')" skeleton="card" @retry="history.load()">
      <UiTable v-if="isTable" :columns="columns" :rows="latestFirst" :row-key="(point) => point.on" :caption="t('worth.chart.title')">
        <template #cell-on="{ row }"><span class="font-semibold">{{ day(row.on) }}</span></template>
        <template v-for="key in (['assets', 'liabilities', 'net'] as const)" :key="key" #[`cell-${key}`]="{ row }"><UiMoney v-bind="row[key]" /></template>
      </UiTable>
      <WorthChart v-else :points="points.map((point) => ({ on: point.on, amount: point.net.amount }))" :currency="history.data.value!.meta.currency" :label="t('worth.chart.label')" :lines="line" />
      <p v-if="history.data.value?.meta.missing_currencies.length" class="mt-3 text-caption text-muted" data-testid="history-missing">{{ t('worth.chart.missing', { currencies: history.data.value.meta.missing_currencies.join(t('worth.comma')) }) }}</p>
      <p v-if="history.data.value?.meta.without_price.length" class="mt-3 text-caption text-muted" data-testid="history-without-price">{{ t('worth.missing.price', { names: goldNames(history.data.value.meta.without_price) }) }}</p>
    </UiAsync>
  </UiCard>
</template>
