<script setup lang="ts">
import type { Money } from '~/types/api'
import type { CashFlow, CashFlowReport, Days } from '../types/reports'
import type { ReportFilters } from '../composables/useReportFilters'

// What the accounts had, what came in and went out, and what they have: every line of it as the API sends it, in the order
// in which it comes to the end.
const props = defineProps<{ of: ReportFilters }>()

const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const labels = useLabels()
const currencies = useCurrencies()
const accounts = useAccounts()
const words = useReportWords(props.of)
const links = useReportLinks()
const report = useReport<CashFlowReport>('cash-flow', props.of)

const parts = ['opening_balances', 'income', 'expense', 'loans_in', 'loans_out', 'moved_in', 'moved_out', 'rate_difference'] as const
type Part = (typeof parts)[number]
const alwaysThere: Part[] = ['income', 'expense']
const goesOut: Part[] = ['expense', 'loans_out', 'moved_out']
const isEmpty = (flow: CashFlow): boolean => parts.every((part) => !flow[part].amount)
const buckets = useBuckets(() => report.data.value, props.of.today, isEmpty)

const isMissing = computed(() => !!report.data.value?.missing_currencies.length)
const missing = computed(() => labels.list((report.data.value?.missing_currencies ?? []).map((code) => isolate(currencies.nameOf(code)))))
/** The period goes on until today or later: its end is what there is now. */
const isNow = computed(() => !!report.data.value && report.data.value.period.to >= props.of.today.value)
/** Accounts that come to zero together are something; <ReportBar> loads them for who may see them. */
const isNothing = computed(() => accounts.list.value?.length === 0 && !!report.data.value && !report.data.value.totals.end_balance.amount && isEmpty(report.data.value.totals))

const sentence = computed(() => {
  const now = report.data.value
  if (!now) return ''
  if (isNothing.value) return t('reports.cash_flow.nothing')
  const { start_balance: start, end_balance: end } = now.totals
  const said = t(`reports.cash_flow.${isNow.value ? 'now' : 'then'}${end.amount < 0 ? '_below' : ''}`, { amount: words.money({ ...end, amount: Math.abs(end.amount) }), day: words.day(now.period.to) })
  const difference = end.amount - start.amount
  // Where something is missing, or the two are further apart than a number can hold, there is nothing true to say.
  if (isMissing.value || !Number.isSafeInteger(difference)) return t('reports.sentence.alone', { sentence: said })
  const comparison = difference ? t(`reports.cash_flow.${difference > 0 ? 'more' : 'less'}`, { amount: words.money({ ...end, amount: Math.abs(difference) }) }) : t('reports.cash_flow.same')
  return t('reports.sentence.with', { sentence: said, comparison })
})

/** The amount as it adds to the balance: what went out below zero. */
const signed = (part: Part, money: Money): Money => (goesOut.includes(part) ? { ...money, amount: -money.amount } : money)
const nameOf = (part: Part): string => t(`reports.cash_flow.${part}${part === 'rate_difference' && isMissing.value ? '_missing' : ''}`)

/** Only income and expenses have a list of just what they are made of: one of transfers has both directions in it. */
const entries = (part: Part, days: Days): string | undefined => (part === 'income' || part === 'expense' ? links.entries({ ...props.of.narrowed.value, type: part, days: { from: days.from, to: days.to } }) : undefined)

const linesOf = (flow: CashFlow, days: Days, all: boolean) =>
  parts
    .filter((part) => flow[part].amount || (all && alwaysThere.includes(part)))
    .map((part) => ({ part, name: nameOf(part), money: signed(part, flow[part]), plus: part !== 'rate_difference' && !goesOut.includes(part), to: entries(part, days) }))

// Without a filter only an account that somebody else hides can be on the other side.
const hasHidden = computed(() => !props.of.narrowed.value.account && !!report.data.value && [report.data.value, ...report.data.value.buckets.map((bucket) => ({ totals: bucket }))].some(({ totals }) => totals.moved_in.amount || totals.moved_out.amount))

const columns = computed(() => {
  const first = buckets.shown.value[0]
  if (!first) return []
  const column = (key: string, tick: string, name: string, money: Money) => ({ key, tick, title: `${name}\n${words.money(money)}`, bars: [{ tone: 'balance' as const, value: money.amount }] })
  return [column('start', t('reports.cash_flow.tick_start'), t('reports.cash_flow.tick_start'), first.start_balance), ...buckets.shown.value.map((bucket) => column(bucket.from, buckets.tickOf(bucket), buckets.nameOf(bucket), bucket.end_balance))]
})
const hasColumns = computed(() => columns.value.some((column) => column.bars.some((bar) => bar.value)))
const hasBelow = computed(() => columns.value.some((column) => column.bars.some((bar) => bar.value < 0)))
</script>

<template>
  <ReportState :pending="report.pending.value" :error="report.error.value" @retry="report.reload()" @clear="of.clear()">
    <div v-if="report.data.value" class="flex flex-col gap-[18px] lg:gap-[22px]">
      <ReportSentence :text="sentence">
        <p v-if="report.data.value.is_converted" class="text-caption text-muted" data-testid="converted">{{ t('reports.cash_flow.converted', { currency: currencies.nameOf(report.data.value.totals.end_balance.currency) }) }}</p>
      </ReportSentence>
      <UiNotice v-if="isMissing" kind="attention" :title="t('reports.cash_flow.missing_title')" data-testid="missing">
        {{ t('reports.cash_flow.missing', { currencies: missing }) }}
        <template v-if="can('multi_currency.view')" #action><UiButton variant="secondary" size="sm" :to="localePath('/app/settings/exchange-rates')">{{ t('reports.cash_flow.rates') }}</UiButton></template>
      </UiNotice>
      <template v-if="!isNothing">
        <UiCard v-if="hasColumns" as="div">
          <ColumnChart
            :columns="columns"
            :label="t('reports.cash_flow.chart', { days: words.days(report.data.value.period) })"
            :legend="[{ tone: 'balance', text: t('reports.cash_flow.balance') }]"
            :note="hasBelow ? t('reports.cash_flow.below_zero') : undefined"
          />
        </UiCard>
        <UiCard :title="t('reports.cash_flow.steps')">
          <dl class="divide-y divide-line" data-testid="steps">
            <div class="flex min-h-14 flex-wrap items-center justify-between gap-x-4 py-1.5" data-step="start_balance">
              <dt class="text-row text-ink">{{ t('reports.cash_flow.start') }}</dt>
              <dd class="text-amount text-ink"><ReportAmount :money="report.data.value.totals.start_balance" /></dd>
            </div>
            <div v-for="line in linesOf(report.data.value.totals, report.data.value.period, true)" :key="line.part" class="flex min-h-14 flex-wrap items-center justify-between gap-x-4 py-1.5" :data-step="line.part">
              <dt class="min-w-0 text-body text-ink">
                {{ line.name }}
                <span v-if="line.part === 'loans_in' || line.part === 'loans_out'" class="block text-caption text-muted">{{ t(`reports.cash_flow.${line.part}_hint`) }}</span>
              </dt>
              <dd class="max-w-full text-amount text-ink"><ReportAmount :money="line.money" :plus="line.plus" :to="line.to" :label="t('reports.trend.link', { name: line.name, bucket: words.days(report.data.value.period), amount: words.money(line.money) })" /></dd>
            </div>
            <div class="flex min-h-14 flex-wrap items-center justify-between gap-x-4 py-1.5" data-step="end_balance">
              <dt class="text-row text-ink">{{ t(`reports.cash_flow.end_${isNow ? 'now' : 'then'}`) }}</dt>
              <dd class="text-amount text-ink"><ReportAmount :money="report.data.value.totals.end_balance" /></dd>
            </div>
          </dl>
          <p v-if="hasHidden" class="mt-3 text-caption text-muted" data-testid="hidden-moves">{{ t('reports.cash_flow.hidden') }}</p>
        </UiCard>
        <UiCard v-if="buckets.shown.value.length > 1" :title="t(`reports.cash_flow.list_${report.data.value.interval}`)">
          <UiList>
            <li v-for="bucket in buckets.listed.value" :key="bucket.from" class="flex flex-col gap-1 py-3" :data-bucket="bucket.from">
              <div class="flex flex-wrap items-baseline justify-between gap-x-4">
                <p class="text-row text-ink">
                  {{ buckets.nameOf(bucket) }}
                  <UiStatus v-if="buckets.statusOf(bucket)" kind="attention" data-testid="partial">{{ buckets.statusOf(bucket) }}</UiStatus>
                </p>
                <p class="flex max-w-full flex-wrap items-baseline gap-x-2"><span class="text-caption text-muted">{{ t('reports.cash_flow.at_end') }}</span><ReportAmount :money="bucket.end_balance" class="text-amount text-ink" /></p>
              </div>
              <dl v-if="!isEmpty(bucket)" class="flex flex-wrap gap-x-6">
                <div v-for="line in linesOf(bucket, bucket, false)" :key="line.part" class="flex min-h-11 max-w-full flex-wrap items-center gap-x-2" :data-step="line.part">
                  <dt class="text-caption text-muted">{{ line.name }}</dt>
                  <dd class="max-w-full text-body text-ink"><ReportAmount :money="line.money" :plus="line.plus" :to="line.to" :label="t('reports.trend.link', { name: line.name, bucket: buckets.nameOf(bucket), amount: words.money(line.money) })" /></dd>
                </div>
              </dl>
            </li>
          </UiList>
          <UiButton v-if="buckets.hasMore.value" variant="link" class="mt-2" :aria-expanded="buckets.isWhole.value" data-testid="all-buckets" @click="buckets.isWhole.value = !buckets.isWhole.value">{{ buckets.isWhole.value ? t('reports.trend.fewer') : t('reports.trend.all', { count: buckets.shown.value.length }) }}</UiButton>
        </UiCard>
      </template>
    </div>
  </ReportState>
</template>
