<script setup lang="ts">
import type { Envelope } from '../types/budgets'

// One envelope: what is left in it. Its name leads to what was spent from it (`to`), and `canAdd` puts more money in.
const props = defineProps<{ envelope: Envelope; to?: string; canAdd?: boolean }>()
defineEmits<{ add: [] }>()

const { t } = useI18n()
const { money } = useBudgetText()

const isOver = computed(() => props.envelope.left.amount < 0)
/** What is left, as a part of what was in it. */
const part = computed(() => (isOver.value || !toSpend(props.envelope).amount ? 0 : 100 - usedPart(props.envelope)))
const about = computed(() => {
  if (isOver.value) return t(props.envelope.rollover ? 'budgets.envelopes.over_stays' : 'budgets.envelopes.over')
  return t('budgets.envelopes.left_of', { amount: money(toSpend(props.envelope)) })
})
</script>

<template>
  <section class="flex flex-col gap-2.5 rounded-card bg-surface px-5 py-[18px]" :data-envelope="envelope.category.id">
    <div class="flex items-center gap-3">
      <CategoryIcon :icon="envelope.category.icon" :color="envelope.category.color" />
      <h2 class="min-w-0 flex-1 text-row break-words text-ink">
        <NuxtLink v-if="to" :to="to" class="touch-area hover:text-primary" data-testid="budget-link"><bdi>{{ envelope.category.name }}</bdi></NuxtLink>
        <bdi v-else>{{ envelope.category.name }}</bdi>
      </h2>
      <UiIconButton v-if="canAdd" icon="plus" :label="t('budgets.envelopes.add_to', { name: isolate(envelope.category.name) })" data-testid="envelope-add" @click="$emit('add')" />
    </div>
    <div>
      <p class="text-stat-lg" :class="isOver ? 'text-attention' : 'text-ink'"><UiMoney v-bind="envelope.left" class="max-w-full flex-wrap" /></p>
      <p class="text-caption" :class="isOver ? 'font-semibold text-attention' : 'text-muted'" data-testid="envelope-about">{{ about }}</p>
    </div>
    <BudgetBar :percent="part" />
  </section>
</template>
