<script setup lang="ts">
// The month of the page, with the one before and the one after. Links, so that the address has the month and "back" works.
//
//   path    of another page that has a month
//   ahead   how many months to come it has
const props = withDefaults(defineProps<{ month: string; now: string; path?: string; ahead?: number }>(), { path: '/app/budgets', ahead: BUDGET_MONTHS_AHEAD })

const { t, locale } = useI18n()
const localePath = useLocalePath()

const to = (month: string): string => localePath({ path: props.path, query: month === props.now ? {} : { month } })
const before = computed(() => addBudgetMonths(props.month, -1))
const after = computed(() => addBudgetMonths(props.month, 1))
const hasBefore = computed(() => isBudgetMonth(before.value))
const hasAfter = computed(() => after.value <= addBudgetMonths(props.now, props.ahead))
const link = 'touch-area inline-flex size-10 shrink-0 items-center justify-center rounded-full bg-surface text-ink transition-colors hover:bg-line'
</script>

<template>
  <nav class="flex flex-wrap items-center gap-x-3 gap-y-2" :aria-label="t('budgets.month.label')" data-testid="month-nav">
    <div class="flex items-center gap-2">
      <NuxtLink v-if="hasBefore" :to="to(before)" :class="link" :aria-label="t('budgets.month.before')" :title="t('budgets.month.before')" data-testid="month-before"><UiIcon name="chevron-left" :size="20" class="rtl:-scale-x-100" /></NuxtLink>
      <p class="text-center sm:min-w-[8.5rem] text-row text-ink" aria-live="polite" data-testid="month">{{ budgetMonthName(month, locale) }}</p>
      <NuxtLink v-if="hasAfter" :to="to(after)" :class="link" :aria-label="t('budgets.month.after')" :title="t('budgets.month.after')" data-testid="month-after"><UiIcon name="chevron-right" :size="20" class="rtl:-scale-x-100" /></NuxtLink>
    </div>
    <NuxtLink v-if="month !== now" :to="to(now)" class="touch-area text-button text-primary hover:text-primary-strong" data-testid="month-now">{{ t('budgets.month.now') }}</NuxtLink>
  </nav>
</template>
