<script setup lang="ts">
import type { CustomEntry, CustomReport } from '../types/reports'

// The lines of the report somebody put together, each with a bar beside the longest, and apart from them what was lent and borrowed.
const props = defineProps<{ report: CustomReport }>()

const { t, locale } = useI18n()
const isFlow = computed(() => props.report.show === 'flow')
const longest = computed(() => Math.max(1, ...props.report.entries.map((entry) => entry.amount.amount)))

/** "Spending in 2026", "Spending in Jul 2026", "Spending, 5 – 11 Dec 2026" */
const heading = computed(() => {
  const { from, to } = props.report.period
  const year = from.slice(0, 4)
  const isYear = from === `${year}-01-01` && to === `${year}-12-31`
  const month = periodDays('this-month', from)
  const isMonth = from === month.from && to === month.to
  const when = isYear ? year : isMonth ? formatMonth(from, locale.value) : formatDays({ from, to }, locale.value)
  return t(isYear || isMonth ? 'reports.make.heading.in' : 'reports.make.heading.days', { what: t(`reports.make.show.${props.report.show}`), when })
})
const isEmpty = computed(() => props.report.entries.every((entry) => !entry.amount.amount && !entry.income?.amount && !entry.expense?.amount))

const percent = computed(() => new Intl.NumberFormat(intlLocale(locale.value), { style: 'percent', maximumFractionDigits: 0, numberingSystem: 'latn' }))
function shareOf(entry: CustomEntry): string {
  const share = entry.share ?? 0
  return entry.amount.amount > 0 && share < 50 ? t('reports.by_category.tiny', { share: percent.value.format(0.01) }) : percent.value.format(share / 10_000)
}
const keyOf = (entry: CustomEntry): string => entry.id ?? entry.period?.from ?? entry.type
</script>

<template>
  <div class="flex flex-col gap-[18px] lg:gap-[22px]">
    <UiCard :title="heading" data-testid="custom-report">
      <template #action>
        <UiMoney v-bind="report.total.amount" class="max-w-full flex-wrap text-section [&>.ltr-run]:break-all" data-testid="custom-total" />
      </template>
      <p v-if="isEmpty" class="text-body text-muted" data-testid="custom-empty">{{ t(`reports.make.empty.${report.show}`) }}</p>
      <ul v-else class="mt-1 lg:mt-2.5" :class="isFlow ? 'flex flex-col gap-4' : 'custom-lines'">
        <li v-for="entry in report.entries" :key="keyOf(entry)" :class="{ 'custom-line': !isFlow }" :data-entry="keyOf(entry)">
          <div v-if="isFlow" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5">
            <bdi class="min-w-0 break-words text-body text-ink">{{ entry.name }}</bdi>
            <UiMoney v-bind="entry.amount" class="max-w-full flex-wrap font-bold [&>.ltr-run]:break-all" />
            <i18n-t keypath="reports.make.in_and_out" tag="p" scope="global" class="basis-full text-caption text-muted">
              <template #income><UiMoney v-bind="entry.income!" /></template>
              <template #expense><UiMoney v-bind="entry.expense!" /></template>
            </i18n-t>
          </div>
          <template v-else>
            <bdi class="custom-name min-w-0 break-words text-body text-ink">{{ entry.name }}</bdi>
            <span class="custom-bar" aria-hidden="true"><span class="block h-2.5 rounded-e-[4px] bg-primary lg:h-[18px]" :style="{ width: `${Math.max(0, (entry.amount.amount / longest) * 100)}%` }" /></span>
            <UiMoney v-bind="entry.amount" class="custom-amount max-w-full flex-wrap justify-end font-bold [&>.ltr-run]:break-all" />
            <span class="custom-share text-end text-caption whitespace-nowrap text-muted">{{ shareOf(entry) }}</span>
          </template>
        </li>
      </ul>
      <p v-if="report.is_overlapping && !isEmpty" class="mt-4 text-caption text-muted" data-testid="overlapping">{{ t('reports.make.overlapping') }}</p>
    </UiCard>

    <UiCard v-if="report.not_counted.length" :title="t('reports.make.not_counted.title')" :description="t('reports.make.not_counted.note')" data-testid="not-counted">
      <dl class="grid gap-x-6 gap-y-3 sm:grid-cols-2 xl:grid-cols-3">
        <div v-for="one in report.not_counted" :key="one.name" class="flex flex-wrap items-baseline justify-between gap-x-4">
          <dt class="text-body text-muted">{{ one.name }}</dt>
          <dd class="max-w-full"><UiMoney v-bind="one.amount" class="max-w-full flex-wrap text-section font-bold [&>.ltr-run]:break-all" /></dd>
        </div>
      </dl>
    </UiCard>
  </div>
</template>

<style scoped>
/* The lines share their columns: a bar is only as long as its amount when every bar starts and could end at the same place. */
.custom-lines {
  display: grid;
  grid-template-columns: minmax(0, 1fr) fit-content(65%);
  gap: 16px 14px;
}
/* On a phone the bar has a line of its own under the name and the amount. */
.custom-line {
  display: grid;
  grid-column: 1 / -1;
  grid-template-columns: subgrid;
  grid-template-areas: 'name amount' 'bar share';
  align-items: center;
  row-gap: 4px;
}
.custom-name { grid-area: name; }
.custom-bar { grid-area: bar; }
.custom-amount { grid-area: amount; }
.custom-share { grid-area: share; }
@media (min-width: 64rem) {
  .custom-lines {
    grid-template-columns: 168px minmax(0, 1fr) minmax(126px, auto) minmax(42px, auto);
    row-gap: 15px;
  }
  .custom-line { grid-template-areas: 'name bar amount share'; }
}
</style>
