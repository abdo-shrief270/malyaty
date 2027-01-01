<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Forecast } from '../types/forecast'

// The widget `forecast_chart`: the balance from today until the next income, or the end of the month.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { today } = useExchangeRates()
const safe = useSafeToSpend()
const { day, isPayday } = useForecastText()

const until = computed(() => safe.data.value?.until ?? null)
const forecast = useRecord<Forecast | null>(async () => {
  if (!until.value) return null
  return (await api.get<ApiData<Forecast>>('/forecast', { query: { months: forecastMonthsTo(today.value, until.value.on) } })).data
})
// A balance changed, or the day it goes to.
watch(safe.data, (now) => now && void forecast.refresh())

const points = computed(() => forecast.data.value?.points.filter((point) => point.on <= (until.value?.on ?? '')).map(({ on, balance }) => ({ on, balance: balance.amount })) ?? [])
const isFlat = computed(() => points.value.every((point) => point.balance === points.value[0]!.balance))
const title = computed(() => (!until.value || (until.value.reason === 'income' && isPayday(until.value.title)) ? t('forecast.widget.title') : t('forecast.widget.title_until', { day: day(until.value.on) })))
const lastLabel = computed(() => (until.value?.title ? t('forecast.widget.last', { day: day(until.value.on), title: isolate(until.value.title) }) : undefined))

const error = computed(() => safe.error.value ?? forecast.error.value)
const pending = computed(() => !error.value && (safe.pending.value || forecast.pending.value || !forecast.data.value))
async function retry(): Promise<void> {
  if (safe.error.value) await safe.retry()
  else await forecast.load()
}
</script>

<template>
  <UiCard :title="title" data-testid="forecast-widget">
    <template v-if="safe.canSee.value" #action>
      <NuxtLink :to="localePath('/app/ahead')" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="look-ahead">{{ t('forecast.widget.ahead') }}</NuxtLink>
    </template>
    <p v-if="!safe.canSee.value" class="text-body text-muted" data-testid="chart-closed">{{ t('forecast.no_access') }}</p>
    <UiAsync v-else :pending="pending" :error="error" :empty="isFlat" skeleton="card" @retry="retry">
      <template #empty><UiEmptyState :message="t('forecast.widget.empty')" /></template>
      <ForecastChart :points="points" :currency="forecast.data.value!.in_accounts.currency" :label="title" :last-label="lastLabel" />
    </UiAsync>
  </UiCard>
</template>
