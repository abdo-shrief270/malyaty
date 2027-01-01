<script setup lang="ts">
import type { Card } from '../types/cards'

// The limit of a card: what is used, what the bank keeps for instalments that are still to come, and what can still be used.
const props = defineProps<{ card: Card }>()
const { t } = useI18n()
const { money } = useCardText()

const parts = computed(() => cardLimitParts(props.card))
const isPassed = computed(() => (props.card.available?.amount ?? 0) < 0)
const figures = computed(() => [
  { key: 'used', dot: 'bg-primary', amount: props.card.used },
  { key: 'kept', dot: 'bg-primary/50', amount: props.card.kept },
  ...(props.card.available ? [{ key: isPassed.value ? 'passed' : 'available', dot: isPassed.value ? 'bg-danger' : 'bg-muted/40', amount: { ...props.card.available, amount: Math.abs(props.card.available.amount) } }] : []),
])
</script>

<template>
  <UiCard v-if="card.settings" :title="t('cards.limit.title', { amount: money(card.settings.limit) })" data-testid="card-limit">
    <!-- The figures under it say the same. -->
    <div class="flex h-3.5 gap-0.5 overflow-hidden rounded-full" aria-hidden="true">
      <div v-if="parts.used" class="bg-primary" :style="{ inlineSize: `${parts.used}%` }" data-testid="limit-used" />
      <div v-if="parts.kept" class="bg-primary/50" :style="{ inlineSize: `${parts.kept}%` }" data-testid="limit-kept" />
      <div class="flex-1 bg-line" />
    </div>
    <dl class="mt-3.5 grid grid-cols-[repeat(auto-fit,minmax(8.5rem,1fr))] gap-x-3 gap-y-4">
      <div v-for="figure in figures" :key="figure.key" class="flex items-center gap-2" :data-figure="figure.key">
        <span class="size-2.5 shrink-0 rounded-full" :class="figure.dot" aria-hidden="true" />
        <div class="min-w-0">
          <dt class="text-caption" :class="figure.key === 'passed' ? 'font-semibold text-danger' : 'text-muted'">{{ t(`cards.limit.${figure.key}`) }}</dt>
          <dd><UiMoney v-bind="figure.amount" class="max-w-full flex-wrap text-amount text-ink" /></dd>
        </div>
      </div>
    </dl>
  </UiCard>
</template>
