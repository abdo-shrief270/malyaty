<script setup lang="ts">
import type { ZakatCalculation, ZakatEstimate } from '../types/zakat'

// How it is worked out, line by line: of today, or as it was when it was paid (`fixed`).
const props = defineProps<{ estimate: ZakatEstimate; fixed: ZakatCalculation | null }>()

const { t } = useI18n()
const { groupName, taken, day } = useZakatText()
const from = computed(() => props.fixed ?? props.estimate)
const off = computed(() => taken(from.value.deducted))
const rate = computed(() => (props.fixed ? zakatRate(props.fixed.calendar) : props.estimate.rate_percent))
const due = computed(() => props.fixed?.due ?? props.estimate.due)
</script>

<template>
  <UiCard :title="t('zakat.how')" data-testid="zakat-breakdown">
    <dl class="divide-y divide-line">
      <div v-for="group in from.counted" :key="group.kind" class="flex flex-wrap items-baseline justify-between gap-x-4 py-2.5" :data-zakat-line="group.kind">
        <dt class="text-body text-muted">{{ groupName(group) }}</dt>
        <dd class="ms-auto"><UiMoney v-bind="group.amount" class="text-amount" /></dd>
      </div>
      <div v-if="off" class="flex flex-wrap items-baseline justify-between gap-x-4 py-2.5" data-zakat-line="owed">
        <dt class="text-body text-muted">{{ t('zakat.owed') }}</dt>
        <dd class="ms-auto"><UiMoney v-bind="off" class="text-amount" /></dd>
      </div>
      <div class="flex flex-wrap items-baseline justify-between gap-x-4 py-2.5" data-zakat-line="total">
        <dt class="text-body text-ink">{{ t('zakat.counts') }}</dt>
        <dd class="ms-auto"><UiMoney v-bind="from.zakatable" class="text-amount" /></dd>
      </div>
      <div v-if="due && due.amount" class="flex flex-wrap items-baseline justify-between gap-x-4 py-2.5" data-zakat-line="due">
        <dt class="text-body text-ink">{{ t('zakat.part', { rate }) }}</dt>
        <dd class="ms-auto"><UiMoney v-bind="due" class="text-amount" /></dd>
      </div>
    </dl>
    <p v-if="fixed" class="mt-2 text-caption text-muted" data-testid="zakat-kept-on">{{ t('zakat.kept_on', { date: day(fixed.calculated_on) }) }}</p>
  </UiCard>
</template>
