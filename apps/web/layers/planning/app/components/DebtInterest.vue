<script setup lang="ts">
import type { Money } from '~/types/api'
import type { DebtPlan } from '../types/debts'

// What the plan costs, what paying only the least would cost, and the difference.
const props = defineProps<{ plan: DebtPlan }>()

const { t } = useI18n()
const rows = computed(() => {
  const { interest, interest_of_least: least, kept } = props.plan
  return [
    { key: 'plan', amount: interest },
    { key: 'least', amount: least },
    ...(kept ? [{ key: 'kept', amount: kept }] : []),
  ] as { key: 'plan' | 'least' | 'kept'; amount: Money | null }[]
})
</script>

<template>
  <UiCard as="div" data-testid="debt-interest">
    <dl class="divide-y divide-line">
      <div v-for="{ key, amount } in rows" :key="key" class="flex flex-wrap items-baseline justify-between gap-x-4 py-2.5" :data-row="key">
        <dt class="text-body" :class="key === 'kept' ? 'font-semibold text-ink' : 'text-muted'">{{ t(`debts.interest.${key}`) }}</dt>
        <dd>
          <UiMoney v-if="amount" v-bind="amount" class="text-amount" :class="key === 'kept' && amount.amount > 0 ? 'text-positive' : 'text-ink'" />
          <span v-else class="text-body font-semibold text-attention">{{ t('debts.interest.endless') }}</span>
        </dd>
      </div>
    </dl>
  </UiCard>
</template>
