<script setup lang="ts">
import type { Money } from '~/types/api'
import type { Forecast } from '../types/forecast'

// The chart as a table, a row for each month: what comes in, what goes out, and what is there on its last day.
const props = defineProps<{ forecast: Forecast; view?: { points: { on: string; with_changes: Money }[] } | null; names?: [string, string] }>()

const { t, locale } = useI18n()
const rows = computed(() =>
  props.forecast.months.map((row) => ({ ...row, changed: props.view?.points.findLast((point) => point.on.startsWith(row.month))?.with_changes ?? null })),
)
const cell = 'py-2.5 ps-3 text-end align-baseline tabular-nums'
/** They are all in one currency, which stands once above them. */
const figure = ({ amount, currency }: Money): string => {
  const { sign, number } = moneyParts(amount, currency, locale.value)
  return `${sign}${number}`
}
</script>

<template>
  <div class="overflow-x-auto" tabindex="0" role="region" :aria-label="t('forecast.table.label')" data-testid="forecast-table">
    <table class="w-full border-collapse text-body" :class="{ 'min-w-[400px]': view }">
      <caption class="text-start text-caption text-muted"><span class="sr-only">{{ t('forecast.table.label') }}, </span>{{ currencyInText(forecast.in_accounts.currency, locale) }}</caption>
      <thead class="text-caption text-muted">
        <tr>
          <th scope="col" class="py-2 text-start font-normal">{{ t('forecast.table.month') }}</th>
          <th scope="col" :class="cell" class="font-normal">{{ t('forecast.table.in') }}</th>
          <th scope="col" :class="cell" class="font-normal">{{ t('forecast.table.out') }}</th>
          <th scope="col" :class="cell" class="font-normal">{{ t('forecast.table.end') }}</th>
          <th v-if="view && names" scope="col" :class="cell" class="font-normal wrap-anywhere">{{ names[1] }}</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-line">
        <tr v-for="row in rows" :key="row.month" :data-month="row.month">
          <th scope="row" class="py-2.5 text-start font-normal text-ink">{{ budgetMonthName(row.month, locale) }}</th>
          <td :class="cell"><span class="ltr-run">{{ figure(row.money_in) }}</span></td>
          <td :class="cell"><span class="ltr-run">{{ figure(row.money_out) }}</span></td>
          <td :class="cell" class="font-semibold"><span class="ltr-run">{{ figure(row.balance) }}</span></td>
          <td v-if="view && names" :class="cell" class="font-semibold"><span v-if="row.changed" class="ltr-run">{{ figure(row.changed) }}</span></td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
