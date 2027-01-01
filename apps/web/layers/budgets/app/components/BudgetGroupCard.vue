<script setup lang="ts">
import type { BudgetGroupMonth } from '../types/budgets'

// Needs, wants or savings in a month: the part of the income it should be, and what it is. More savings than planned is no fault.
const props = defineProps<{ group: BudgetGroupMonth; days: { from: string; to: string }; hasIncome: boolean }>()

const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const { money, positive } = useBudgetText()
const links = useBudgetLinks()

const icons = { needs: 'house', wants: 'coffee', savings: 'piggy-bank' } as const
const isSavings = computed(() => props.group.group === 'savings')
const isOver = computed(() => props.group.left.amount < 0)
const standing = computed(() => standingOf(props.group, props.group.thresholds_passed))
const status = computed(() => {
  const { left } = props.group
  if (!props.hasIncome) return null
  if (isSavings.value) return left.amount > 0 ? { text: t('budgets.percent.to_go', { amount: money(left) }), class: 'text-ink' } : { text: t('budgets.percent.saved'), class: 'text-positive' }
  if (isOver.value) return { text: t('budgets.over', { amount: money(positive(left)) }), class: 'text-attention' }
  return { text: t('budgets.left', { amount: money(left) }), class: 'text-ink' }
})
const kind = computed(() => {
  if (isSavings.value) return props.hasIncome && props.group.left.amount <= 0 ? 'positive' : 'primary'
  return ['over', 'near'].includes(standing.value) ? 'attention' : 'primary'
})

/** The ones most was spent in. */
const MOST = 5
const parts = computed(() => props.group.categories.slice(0, MOST).map(({ category }) => ({ key: category?.id ?? 'none', name: category?.name ?? t('budgets.no_category'), to: links.spent({ category: category?.id ?? null }, props.days) })))
const rest = computed(() => props.group.categories.length - parts.value.length)
const showsGoals = computed(() => isSavings.value && can('goals.view'))
</script>

<template>
  <section class="flex flex-col gap-3 rounded-card bg-surface p-[22px]" :data-group="group.group">
    <div class="flex items-center gap-3">
      <span class="inline-flex size-10 shrink-0 items-center justify-center rounded-full bg-ground text-primary-strong" aria-hidden="true"><UiIcon :name="icons[group.group]" :size="20" /></span>
      <div class="min-w-0">
        <h2 class="text-section text-ink">{{ t(`budgets.groups.${group.group}`) }}</h2>
        <p class="text-caption text-muted">{{ t('budgets.percent.of_income', { percent: group.target_percent }) }}</p>
      </div>
    </div>
    <div>
      <p class="text-stat-lg text-ink"><UiMoney v-bind="group.spent" class="max-w-full flex-wrap" /></p>
      <p class="text-caption text-muted">{{ t('budgets.of', { amount: money(group.amount) }) }}</p>
    </div>
    <BudgetBar :percent="usedPart(group)" :kind="kind" />
    <p v-if="status" class="text-body font-semibold" :class="status.class" data-testid="group-left">{{ status.text }}</p>
    <p v-if="parts.length || showsGoals" class="text-caption break-words text-muted" data-testid="group-parts">
      <template v-for="(part, index) in parts" :key="part.key">{{ index ? t('categories.comma') : '' }}<NuxtLink v-if="part.to" :to="part.to" class="touch-area underline decoration-muted/50 underline-offset-4 hover:text-primary" data-testid="budget-link"><bdi>{{ part.name }}</bdi></NuxtLink><bdi v-else>{{ part.name }}</bdi></template>
      <template v-if="rest > 0">{{ t('categories.comma') }}{{ t('budgets.percent.more', { count: rest }) }}</template>
      <template v-if="showsGoals">{{ parts.length ? t('categories.comma') : '' }}<NuxtLink :to="localePath('/app/goals')" class="touch-area underline decoration-muted/50 underline-offset-4 hover:text-primary" data-testid="to-goals">{{ t('budgets.percent.your_goals') }}</NuxtLink></template>
    </p>
  </section>
</template>
