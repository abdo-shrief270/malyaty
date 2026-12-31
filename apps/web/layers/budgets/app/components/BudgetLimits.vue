<script setup lang="ts">
import type { BudgetMonthOf, BudgetStatus } from '../types/budgets'

// A month with a limit for each category: what may still be spent of all of them, and how far each one is.
//
//   when   the month is over, runs, or is still to come
const props = defineProps<{ plan: BudgetStatus; when: 'past' | 'now' | 'ahead'; canPlan: boolean }>()

const { t } = useI18n()
const localePath = useLocalePath()
const { money, counted, monthName, positive } = useBudgetText()
const links = useBudgetLinks()

const days = computed(() => budgetMonthDays(props.plan.month))
const limits = computed(() => props.plan.budgets.filter(({ budget }) => budget.category))
const total = computed(() => props.plan.total)
const label = computed(() => {
  if ((total.value?.left.amount ?? 0) < 0) return t('budgets.limits.over')
  return t(`budgets.limits.left_${props.when}`, { month: monthName(props.plan.month) })
})
const about = computed(() => {
  const { days_left: left, per_day: each } = props.plan
  if (!total.value || props.when === 'ahead') return ''
  if (left && each?.amount) return counted('budgets.limits.per_day', left, { amount: money(wholeUnits(each)) })
  return t('budgets.limits.of_all', { spent: money(total.value.spent), amount: money(toSpend(total.value)) })
})

const names = computed(() => new Map(limits.value.map(({ budget }) => [budget.scope_id, budget.category!.name])))
/** It counts in the limit it is inside of as well. */
function insideOf({ budget }: BudgetMonthOf): string | undefined {
  const parent = names.value.get(budget.category!.parent_id ?? '')
  return parent ? t('budgets.limits.inside', { name: isolate(parent) }) : undefined
}
</script>

<template>
  <div class="flex flex-col gap-[22px]" data-testid="limits">
    <UiEmptyState v-if="!limits.length" :message="t(when === 'past' ? 'budgets.limits.none_then' : 'budgets.limits.empty')" :action-label="canPlan && when !== 'past' ? t('budgets.limits.start') : undefined" :action-to="canPlan && when !== 'past' ? localePath('/app/budgets/setup') : undefined" />
    <template v-else>
      <BudgetFigure v-if="total" :label="label" v-bind="positive(total.left)" :about="about" />
      <UiCard :title="t('budgets.limits.title')">
        <template v-if="total" #action><span class="text-caption text-muted" data-testid="limits-total">{{ t('budgets.of_total', { spent: money(total.spent), amount: money(toSpend(total)) }) }}</span></template>
        <ul class="divide-y divide-line">
          <BudgetRow
            v-for="item in limits"
            :key="item.budget.id"
            :name="item.budget.category!.name"
            :usage="item"
            :passed="item.thresholds_passed"
            :note="insideOf(item)"
            :to="when === 'ahead' ? undefined : links.spent({ category: item.budget.scope_id }, days)"
            :data-budget-id="item.budget.id"
          >
            <template #icon><CategoryIcon :icon="item.budget.category!.icon" :color="item.budget.category!.color" /></template>
          </BudgetRow>
        </ul>
      </UiCard>
    </template>
  </div>
</template>
