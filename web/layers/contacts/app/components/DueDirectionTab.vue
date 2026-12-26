<script setup lang="ts">
import type { DueDirection, DueTotals } from '../types/contacts'
import type { DueFilter } from '../utils/contacts'

// "They owe you" or "You owe" with its total, as the API adds it up over everything that matches the filters, and the
// currencies that are not in it; pressing it shows those amounts. What the total counts follows the filter: what is
// left, or what was paid.
const props = defineProps<{ direction: DueDirection; pressed: boolean; status: DueFilter['status']; totals: DueTotals | null; pending: boolean }>()

const { t, locale } = useI18n()
const labels = useLabels()
const total = computed(() => {
  // Cancelled amounts count in no total.
  if (!props.totals || props.status === 'cancelled') return null
  return props.totals[props.direction][props.status === 'settled' ? 'amount' : 'remaining']
})
const missing = computed(() => (total.value ? (props.totals?.unconverted_currencies ?? []) : []))
/** Nothing of it could be converted, so there is no total. */
const hasTotal = computed(() => !!total.value && (total.value.amount !== 0 || !missing.value.length))
</script>

<template>
  <button
    type="button"
    class="flex min-w-0 flex-col items-start rounded-tile px-[18px] py-4 text-start transition-colors"
    :class="pressed ? 'bg-primary-soft text-primary-strong' : 'bg-surface text-ink hover:bg-line'"
    :aria-pressed="pressed"
    :data-testid="`direction-${direction}`"
  >
    <span class="flex items-center gap-1.5 text-caption" :class="pressed ? 'font-bold' : 'text-muted'">
      <UiIcon v-if="pressed" name="check" :size="16" />
      {{ t(`dues.directions.${direction}.${status === 'settled' ? 'paid' : 'of_all'}`) }}
    </span>
    <span v-if="total && hasTotal" class="flex max-w-full flex-wrap items-baseline gap-x-1.5 text-stat lg:text-stat-lg" data-testid="direction-total">
      <span v-if="totals?.is_converted" class="text-caption">{{ t('dues.totals.about') }}</span>
      <UiMoney v-bind="total" class="min-w-0 wrap-anywhere" />
    </span>
    <span v-else-if="!total && pending" aria-hidden="true" class="mt-2 h-6 w-24 animate-pulse rounded-full bg-line motion-reduce:animate-none" />
    <span v-if="missing.length" class="text-caption font-semibold text-attention" data-testid="without">{{ t(hasTotal ? 'dues.totals.without' : 'dues.totals.no_total', { currencies: labels.list(missing.map((code) => currencyInText(code, locale))) }) }}</span>
  </button>
</template>
