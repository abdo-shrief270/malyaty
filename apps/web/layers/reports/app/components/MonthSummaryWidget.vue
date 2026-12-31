<script setup lang="ts">
// The dashboard widget `month_summary`: this month until today, with what was spent beside the month before. Before anything
// is recorded in the month it leads to the first entry.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const { today } = useExchangeRates()
const { data, failed, retry } = useReportWidget('month_summary')
const words = useReportWords({ period: computed(() => 'this-month' as const), today })
const links = useReportLinks()

const isEmpty = computed(() => !!data.value && !data.value.income.amount && !data.value.expense.amount)
const lines = computed(() => {
  const now = data.value
  return now && [
    { key: 'income', name: t('reports.trend.in'), money: now.income, plus: true, to: links.entries({ type: 'income', days: now.period }) },
    { key: 'expense', name: t('reports.trend.out'), money: now.expense, plus: false, to: links.entries({ type: 'expense', days: now.period }) },
    { key: 'net', name: t('reports.trend.net'), money: now.net, plus: false, to: undefined },
  ]
})
const comparison = computed(() => {
  const now = data.value
  if (!now) return ''
  const text = words.compared(now.expense, now.previous.expense, t('reports.before.this-month_so_far'))
  return text ? t('reports.widgets.spent', { comparison: text }) : t('reports.widgets.spent_no_previous')
})
</script>

<template>
  <UiCard :title="t('reports.widgets.month_summary')" class="h-full outline-none" tabindex="-1" data-testid="month-summary">
    <template v-if="data" #action>
      <NuxtLink :to="localePath('/app/reports')" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="to-reports">{{ t('reports.widgets.open') }}</NuxtLink>
    </template>
    <UiErrorState v-if="failed" :message="t('states.error')" @retry="retry" />
    <UiAsync v-else :pending="!data" :empty="isEmpty" :skeleton-count="2">
      <template #empty>
        <UiEmptyState :message="t('reports.widgets.empty')" :action-label="can('transactions.create') ? t('reports.widgets.first') : undefined" :action-to="can('transactions.create') ? localePath('/app/transactions/new') : undefined" />
      </template>
      <dl class="divide-y divide-line">
        <div v-for="line in lines" :key="line.key" class="flex min-h-12 flex-wrap items-center justify-between gap-x-4" :data-line="line.key">
          <dt class="text-body text-muted">{{ line.name }}</dt>
          <dd class="max-w-full text-amount text-ink"><ReportAmount :money="line.money" :plus="line.plus" :to="line.to" :label="t('reports.trend.link', { name: line.name, bucket: t('reports.widgets.month_summary'), amount: words.money(line.money) })" /></dd>
        </div>
      </dl>
      <p class="mt-2 text-caption wrap-anywhere text-muted" data-testid="month-comparison">{{ comparison }}</p>
    </UiAsync>
  </UiCard>
</template>
