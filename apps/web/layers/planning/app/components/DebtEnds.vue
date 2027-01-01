<script setup lang="ts">
import type { DebtPlan, PlannedDebt } from '../types/debts'

// When each debt ends: a bar for each, from this month to the one in which the last of them is paid. The words beside it say the same.
const props = defineProps<{ plan: DebtPlan }>()

/** More months than that are too thin to count, and the bar is one piece. */
const MOST_PIECES = 24

const { t } = useI18n()
const { monthName, withRate, endText, debtPath } = useDebtText(() => props.plan)

const last = computed(() => props.plan.debts.reduce<string>((latest, debt) => (debt.ends_on && debt.ends_on > latest ? debt.ends_on : latest), props.plan.starts_on))
const months = computed(() => debtMonths(props.plan.starts_on, last.value) + 1)
/** One without an end is still there at the end. */
const monthsOf = (debt: PlannedDebt): number => (debt.ends_on ? debtMonths(props.plan.starts_on, debt.ends_on) + 1 : months.value)
const rows = computed(() => props.plan.debts.map((debt) => ({ debt, months: monthsOf(debt), to: debtPath(debt.record) })))
</script>

<template>
  <UiCard :title="t('debts.ends')" data-testid="debt-ends">
    <ul>
      <li v-for="{ debt, months: own, to } in rows" :key="debt.record.id" class="grid gap-2 border-b border-line py-3" :data-debt="debt.record.id">
        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
          <NuxtLink v-if="to" :to="to" class="min-w-0 text-row-title break-words text-ink hover:text-primary">{{ withRate(debt) }}</NuxtLink>
          <span v-else class="min-w-0 text-row-title break-words text-ink">{{ withRate(debt) }}</span>
          <span class="text-caption" :class="debt.ends_on ? 'text-muted' : 'font-semibold text-attention'">{{ endText(debt) }}</span>
        </div>
        <div v-if="months <= MOST_PIECES" class="flex gap-[3px]" aria-hidden="true">
          <span v-for="month in months" :key="month" class="h-3.5 flex-1 rounded-[4px]" :class="month <= own ? 'bg-primary' : 'bg-line'" />
        </div>
        <div v-else class="h-3.5 overflow-hidden rounded-[4px] bg-line" aria-hidden="true">
          <span class="block h-full rounded-[4px] bg-primary" :style="{ width: `${Math.round((own / months) * 1000) / 10}%` }" />
        </div>
      </li>
    </ul>
    <p v-if="months > 1" class="flex justify-between gap-3 pt-2 text-caption text-muted" aria-hidden="true" data-testid="debt-axis">
      <span>{{ monthName(plan.starts_on, months > 12) }}</span><span>{{ monthName(last) }}</span>
    </p>
  </UiCard>
</template>
