<script setup lang="ts">
import type { BudgetPercentage, BudgetStatus } from '../types/budgets'

// A month in needs, wants and savings: what was received, and where it goes.
const props = defineProps<{ plan: BudgetStatus; percentage: BudgetPercentage; when: 'past' | 'now' | 'ahead' }>()

const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const { money, monthName } = useBudgetText()
const { list } = useLabels()

const days = computed(() => budgetMonthDays(props.plan.month))
const about = computed(() => {
  if (props.when === 'ahead') return t('budgets.percent.ahead', { month: monthName(props.plan.month) })
  if (props.when === 'past') return props.percentage.has_income ? t('budgets.percent.about_past', { month: monthName(props.plan.month) }) : t('budgets.percent.no_income_then')
  return t(props.percentage.has_income ? 'budgets.percent.about' : 'budgets.percent.no_income')
})
</script>

<template>
  <div class="flex flex-col gap-[22px]" data-testid="percentages">
    <BudgetFigure :label="t('budgets.percent.received')" v-bind="plan.income" :about="about" />
    <div class="grid items-stretch gap-4 md:grid-cols-2 xl:grid-cols-3">
      <BudgetGroupCard v-for="group in percentage.groups" :key="group.group" :group="group" :days="days" :has-income="percentage.has_income" />
    </div>
    <UiCard v-if="percentage.without_group.spent.amount" :title="t('budgets.percent.without')" :description="t('budgets.percent.without_text', { amount: money(percentage.without_group.spent) })" data-testid="without-group">
      <template v-if="can('categories.update')" #action>
        <NuxtLink :to="localePath('/app/settings/categories')" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="to-categories">{{ t('budgets.percent.choose_groups') }}</NuxtLink>
      </template>
      <BudgetSpentList :categories="percentage.without_group.categories" :days="days" />
    </UiCard>
    <p v-if="percentage.unconverted_currencies.length" class="text-caption text-muted" data-testid="unconverted">{{ t('budgets.percent.unconverted', { currencies: list(percentage.unconverted_currencies.map((code) => isolate(code))) }) }}</p>
  </div>
</template>
