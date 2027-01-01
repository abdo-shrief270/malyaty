<script setup lang="ts">
import type { BudgetScope } from '../composables/useScopeNames'
import type { BudgetGroupKey, BudgetsWidgetData } from '../types/budgets'

// The dashboard widget `budgets`: what may still be spent this month, and the parts of the plan that are closest to their end.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { money, counted, leftText, positive } = useBudgetText()

const widget = useRecord(async () => {
  const { widgets } = await api.get<{ widgets: { key: string; data: BudgetsWidgetData | null }[] }>('/dashboard', { query: { keys: 'budgets' } })
  const data = widgets[0]?.data
  if (!data) throw new Error('The dashboard has no data for this widget.')
  return data
})
const data = computed(() => widget.data.value)
const idsOf = (scope: BudgetScope) => () => (data.value?.rows ?? []).filter((row) => row.type === scope).map((row) => row.id)
const projects = useScopeNames('project', idsOf('project'))
const costCenters = useScopeNames('cost_center', idsOf('cost_center'))

const rows = computed(() =>
  (data.value?.rows ?? []).flatMap((row) => {
    // Who may not see projects or cost centers, or has them switched off, gets no row without a name.
    if (row.type === 'project' && !can('projects.view')) return []
    if (row.type === 'cost_center' && !can('cost_centers.view')) return []
    const name = row.category?.name ?? (row.type === 'budget_group' ? t(`budgets.groups.${row.id as BudgetGroupKey}`) : row.type === 'cost_center' ? (costCenters.nameOf(row.id) ?? t('budgets.cost_centers.unnamed')) : (projects.nameOf(row.id) ?? t('budgets.projects.unnamed')))
    const isSavings = row.type === 'budget_group' && row.id === 'savings'
    const standing = isSavings ? 'fine' : standingOf(row, row.thresholds_passed)
    const left = isSavings ? (row.left.amount > 0 ? t('budgets.percent.to_go', { amount: money(row.left) }) : t('budgets.percent.saved')) : leftText(row, standing)
    return { key: `${row.type}-${row.id}`, name, left, part: usedPart(row), isMarked: ['over', 'near'].includes(standing) }
  }),
)
const about = computed(() => {
  const now = data.value
  if (!now?.total) return null
  const { left } = now.total
  if (left.amount < 0) return { label: t(now.mode === 'percentage' ? 'budgets.widget.over_income' : 'budgets.limits.over'), amount: positive(left), day: '' }
  const day = now.per_day?.amount ? counted('budgets.limits.per_day', now.days_left, { amount: money(wholeUnits(now.per_day)) }) : ''
  return { label: t(now.mode === 'percentage' ? 'budgets.widget.left_income' : 'budgets.limits.left_now'), amount: left, day }
})
const isEmpty = computed(() => data.value?.mode === 'none' && !rows.value.length)
const canPlan = computed(() => can('budgets.manage'))
</script>

<template>
  <UiCard :title="t('budgets.widget.title')" data-testid="budgets-widget">
    <template v-if="data && !isEmpty" #action>
      <NuxtLink :to="localePath('/app/budgets')" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-budgets">{{ t('work.see_all') }}</NuxtLink>
    </template>
    <UiAsync :pending="widget.pending.value" :error="widget.error.value" :empty="isEmpty" @retry="widget.load()">
      <template #empty>
        <UiEmptyState :message="t(canPlan ? 'budgets.widget.empty' : 'budgets.empty_member')" :action-label="canPlan ? t('budgets.start') : undefined" :action-to="canPlan ? localePath('/app/budgets/setup') : undefined" />
      </template>
      <div v-if="about" class="mb-3">
        <p class="text-caption text-muted">{{ about.label }}</p>
        <p class="text-stat-lg text-ink" data-testid="budgets-widget-left"><UiMoney v-bind="about.amount" class="max-w-full flex-wrap" /></p>
        <p v-if="about.day" class="text-caption text-muted">{{ about.day }}</p>
      </div>
      <p v-if="!rows.length" class="text-body text-muted">{{ t('budgets.widget.no_rows') }}</p>
      <ul v-else class="flex flex-col gap-3.5">
        <li v-for="row in rows" :key="row.key" class="flex flex-col gap-1.5">
          <p class="flex flex-wrap items-baseline justify-between gap-x-2.5">
            <bdi class="min-w-0 text-body font-semibold break-words text-ink">{{ row.name }}</bdi>
            <UiStatus :kind="row.isMarked ? 'attention' : 'neutral'">{{ row.left }}</UiStatus>
          </p>
          <BudgetBar :percent="row.part" :kind="row.isMarked ? 'attention' : 'primary'" />
        </li>
      </ul>
    </UiAsync>
  </UiCard>
</template>
