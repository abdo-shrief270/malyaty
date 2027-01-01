<script setup lang="ts">
import type { BudgetUsage } from '../types/budgets'

// One limit: how much of it is spent. With `to` the whole row leads to the transactions behind it, except what is in the
// slot `end`. `note` is a line about the limit itself.
const props = defineProps<{ name: string; usage: BudgetUsage; passed: number[]; to?: string; note?: string }>()

const { t } = useI18n()
const { money, leftText, positive } = useBudgetText()

const standing = computed(() => standingOf(props.usage, props.passed))
const isMarked = computed(() => ['over', 'near'].includes(standing.value))
const carried = computed(() => {
  const { carried_over: amount } = props.usage
  if (!amount.amount) return ''
  return t(amount.amount > 0 ? 'budgets.carried' : 'budgets.carried_less', { amount: money(positive(amount)) })
})
</script>

<template>
  <li class="relative flex items-center gap-3.5 py-[13px]" :data-standing="standing">
    <slot name="icon" />
    <div class="flex min-w-0 flex-1 flex-col gap-[7px]">
      <p class="flex flex-wrap items-baseline justify-between gap-x-2.5">
        <NuxtLink v-if="to" :to="to" class="min-w-0 text-row break-words text-ink after:absolute after:inset-0 after:rounded-nav focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary" data-testid="budget-link"><bdi>{{ name }}</bdi></NuxtLink>
        <bdi v-else class="min-w-0 text-row break-words text-ink">{{ name }}</bdi>
        <UiStatus :kind="isMarked ? 'attention' : 'neutral'" data-testid="budget-left">{{ leftText(usage, standing) }}</UiStatus>
      </p>
      <BudgetBar :percent="usedPart(usage)" :kind="isMarked ? 'attention' : 'primary'" />
      <p class="flex flex-wrap justify-between gap-x-2.5 text-caption text-muted">
        <span>{{ t('budgets.spent', { amount: money(usage.spent) }) }}</span>
        <span>{{ t('budgets.of', { amount: money(toSpend(usage)) }) }}</span>
      </p>
      <p v-if="note || carried" class="-mt-1 text-caption text-muted" data-testid="budget-note">{{ [note, carried].filter(Boolean).join(' · ') }}</p>
    </div>
    <div v-if="$slots.end" class="relative z-10 shrink-0"><slot name="end" /></div>
  </li>
</template>
