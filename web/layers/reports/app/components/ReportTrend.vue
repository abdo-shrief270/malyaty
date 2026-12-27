<script setup lang="ts">
import type { Days, TrendReport } from '../types/reports'
import type { ReportFilters } from '../composables/useReportFilters'

// What came in and went out, month by month or week by week, and the difference. With a category there is only one of the
// two, and no difference to speak of.
const props = defineProps<{ of: ReportFilters }>()

const { t } = useI18n()
const words = useReportWords(props.of)
const links = useReportLinks()
const report = useReport<TrendReport>('trend', props.of)
const buckets = useBuckets(() => report.data.value, props.of.today, (bucket) => !bucket.income.amount && !bucket.expense.amount)

const sides = computed(() => (['income', 'expense'] as const).filter((side) => !props.of.categoryKind.value || props.of.categoryKind.value === side))
const wordOf = { income: 'in', expense: 'out' } as const
const isNothing = computed(() => !report.data.value?.totals.income.amount && !report.data.value?.totals.expense.amount)

const sentence = computed(() => {
  const now = report.data.value
  if (!now) return ''
  const during = words.during(now.period)
  const { income, expense, net } = now.totals
  const [only] = sides.value
  if (sides.value.length === 1) {
    const amount = now.totals[only!]
    return t('reports.sentence.alone', { sentence: amount.amount ? t(`reports.sentence.${only}`, { amount: words.money(amount), during }) : t(`reports.sentence.no_${only}`, { during }) })
  }
  if (isNothing.value) return t('reports.trend.nothing', { during })
  const said = net.amount > 0 ? 'more' : net.amount < 0 ? 'less' : 'even'
  return t(`reports.trend.${said}`, { income: words.money(income), expense: words.money(expense), net: words.money({ ...net, amount: Math.abs(net.amount) }), during })
})

const columns = computed(() =>
  buckets.shown.value.map((bucket) => ({
    key: bucket.from,
    tick: buckets.tickOf(bucket),
    title: [buckets.nameOf(bucket), ...sides.value.map((side) => `${t(`reports.trend.${wordOf[side]}`)}: ${words.money(bucket[side])}`)].join('\n'),
    bars: sides.value.map((side) => ({ tone: wordOf[side], value: side === 'income' ? bucket.income.amount : -bucket.expense.amount })),
  })),
)
const legend = computed(() => sides.value.map((side) => ({ tone: wordOf[side], text: t(`reports.trend.${sides.value.length === 1 ? wordOf[side] : side === 'income' ? 'above' : 'below'}`) })))
const tallest = computed(() => {
  const currency = report.data.value!.totals.net.currency
  return t('reports.trend.tallest', { amount: words.money({ amount: Math.max(...buckets.shown.value.flatMap((bucket) => sides.value.map((side) => bucket[side].amount))), currency }) })
})

const listed = computed(() => [{ key: 'bucket', label: t('reports.trend.bucket') }, ...[...sides.value, ...(sides.value.length === 2 ? (['net'] as const) : [])].map((key) => ({ key, label: t(`reports.trend.${key === 'net' ? 'net' : wordOf[key]}`), align: 'end' as const }))])
const entries = (type: 'income' | 'expense', days: Days): string | undefined => links.entries({ ...props.of.narrowed.value, type, days: { from: days.from, to: days.to } })
</script>

<template>
  <ReportState :pending="report.pending.value" :error="report.error.value" @retry="report.reload()" @clear="of.clear()">
    <div v-if="report.data.value" class="flex flex-col gap-[18px] lg:gap-[22px]">
      <ReportSentence :text="sentence" />
      <template v-if="!isNothing">
        <UiCard as="div">
          <ColumnChart :columns="columns" :label="t(`reports.trend.chart_${report.data.value.interval}`, { days: words.days(report.data.value.period) })" :legend="legend" :note="tallest" />
        </UiCard>
        <div v-if="sides.length === 2" class="grid grid-cols-2 gap-3 lg:grid-cols-3" data-testid="report-totals">
          <UiStatTile v-for="side in sides" :key="side" :label="t(`reports.trend.${wordOf[side]}`)" :data-total="side">
            <ReportAmount :money="report.data.value.totals[side]" :plus="side === 'income'" :to="entries(side, report.data.value.period)" :label="t('reports.trend.link', { name: t(`reports.trend.${wordOf[side]}`), bucket: words.days(report.data.value.period), amount: words.money(report.data.value.totals[side]) })" />
          </UiStatTile>
          <UiStatTile :label="t('reports.trend.net')" class="max-lg:col-span-2" data-total="net"><span class="inline-flex min-h-11 items-center"><ReportAmount :money="report.data.value.totals.net" /></span></UiStatTile>
        </div>
        <UiCard :title="t(`reports.trend.list_${report.data.value.interval}`)">
          <UiTable :columns="listed" :rows="buckets.listed.value" :row-key="(bucket) => bucket.from" :caption="t(`reports.trend.list_${report.data.value.interval}`)">
            <template #cell-bucket="{ row }">
              <span class="font-semibold" :data-bucket="row.from">{{ buckets.nameOf(row) }}</span>
              <UiStatus v-if="buckets.statusOf(row)" kind="attention" class="block max-md:text-end" data-testid="partial">{{ buckets.statusOf(row) }}</UiStatus>
            </template>
            <template v-for="side in sides" :key="side" #[`cell-${side}`]="{ row }">
              <ReportAmount :money="row[side]" :plus="side === 'income'" :to="entries(side, row)" :label="t('reports.trend.link', { name: t(`reports.trend.${wordOf[side]}`), bucket: buckets.nameOf(row), amount: words.money(row[side]) })" />
            </template>
            <template #cell-net="{ row }"><ReportAmount :money="row.net" /></template>
          </UiTable>
          <UiButton v-if="buckets.hasMore.value" variant="link" class="mt-2" :aria-expanded="buckets.isWhole.value" data-testid="all-buckets" @click="buckets.isWhole.value = !buckets.isWhole.value">{{ buckets.isWhole.value ? t('reports.trend.fewer') : t('reports.trend.all', { count: buckets.shown.value.length }) }}</UiButton>
        </UiCard>
      </template>
    </div>
  </ReportState>
</template>
