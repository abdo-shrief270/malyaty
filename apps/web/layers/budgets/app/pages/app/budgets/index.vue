<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { BudgetStatus, EnvelopeMonth } from '../../../types/budgets'

// The plan of a month, in the way that held then: limits, envelopes or percentages. The month is in the address.
const { t } = useI18n()
const localePath = useLocalePath()
const router = useRouter()
const api = useWorkspaceApi()
const { can, capabilities } = useCapabilities()
const { today } = useExchangeRates()
const { monthName } = useBudgetText()
useHead({ title: () => t('budgets.title') })

const canView = computed(() => can('budgets.view'))
const now = computed(() => budgetMonthOf(today.value))
const { filters } = useQueryFilters(['month'])
const month = computed(() => (isBudgetMonth(filters.month) && filters.month <= addBudgetMonths(now.value, BUDGET_MONTHS_AHEAD) ? filters.month : now.value))

const page = useRecord<{ plan: BudgetStatus; envelopes: EnvelopeMonth | null } | null>(async () => {
  if (!canView.value) return null
  const query = { month: month.value }
  const plan = (await api.get<ApiData<BudgetStatus>>('/budgets/status', { query })).data
  return { plan, envelopes: plan.mode === 'envelope' ? (await api.get<ApiData<EnvelopeMonth>>('/envelopes', { query })).data : null }
})
watch(month, () => {
  void page.load()
  // At the last month the arrow goes away.
  void keepFocusOn('[data-testid="month-before"]', '[data-testid="month-after"]')
})
const shown = computed(() => page.data.value)
const mode = computed(() => shown.value?.plan.mode ?? 'none')
const when = computed(() => (month.value < now.value ? 'past' : month.value > now.value ? 'ahead' : 'now'))

const canPlan = computed(() => can('budgets.manage'))
/** The present way, when it is not that of the month on screen. */
const hadOtherWay = computed(() => when.value === 'past' && mode.value !== 'none' && mode.value !== capabilities.value?.workspace.budget_mode)
const hasChange = computed(() => when.value === 'now' && mode.value !== 'none' && (canPlan.value || (mode.value === 'envelope' && can('budgets.update'))))
const isShared = computed(() => (capabilities.value?.limits.members?.used ?? 1) > 1)

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(): Promise<void> {
  await page.load()
  await giveFocusBack()
}
const show = (to: string): void => void router.push(localePath({ path: '/app/budgets', query: { month: to } }))
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <template v-if="!canView">
      <UiPageHeader :title="t('budgets.title')" />
      <SettingsNoAccess />
    </template>
    <div v-else class="flex flex-col gap-[22px]">
      <UiPageHeader :title="t('budgets.title')" class="mb-0!">
        <template #actions>
          <BudgetMonthNav :month="month" :now="now" />
          <UiButton v-if="!page.pending.value && hasChange" variant="secondary" icon="pencil" :to="localePath('/app/budgets/setup')" data-testid="change-plan">{{ t(mode === 'category_limit' ? 'budgets.change_limits' : 'budgets.change_plan') }}</UiButton>
        </template>
      </UiPageHeader>

      <UiSkeleton v-if="page.pending.value" shape="card" />
      <UiErrorState v-else-if="page.error.value || !shown" :error="page.error.value" @retry="retry" />
      <template v-else>
        <UiNotice v-if="page.stale.value" kind="attention" data-testid="stale">
          {{ t('contacts.stale') }}
          <template #action><UiButton variant="secondary" size="sm" @click="page.refresh()">{{ t('states.retry') }}</UiButton></template>
        </UiNotice>
        <p v-if="hadOtherWay" class="text-body text-muted" data-testid="other-way">{{ t('budgets.other_way', { month: monthName(month), way: t(`budgets.ways.${mode}.title`) }) }}</p>

        <BudgetLimits v-if="mode === 'category_limit'" :plan="shown.plan" :when="when" :can-plan="canPlan" />
        <BudgetEnvelopes v-else-if="mode === 'envelope' && shown.envelopes" :plan="shown.envelopes" :when="when" :reload="page.refresh" @changed="page.refresh()" />
        <BudgetPercent v-else-if="mode === 'percentage' && shown.plan.percentage" :plan="shown.plan" :percentage="shown.plan.percentage" :when="when" />
        <UiCard v-else data-testid="no-plan">
          <UiEmptyState v-if="when === 'past'" :message="t('budgets.none_then', { month: monthName(month) })" :action-label="t('budgets.month.now')" action-icon="calendar" :action-to="localePath('/app/budgets')" />
          <UiEmptyState v-else :message="t(canPlan ? 'budgets.empty' : 'budgets.empty_member')" :action-label="canPlan ? t('budgets.start') : undefined" :action-to="canPlan ? localePath('/app/budgets/setup') : undefined" />
        </UiCard>

        <BudgetScopeLimits v-if="can('projects.view')" scope="project" :plan="shown.plan" :now="now" :refresh="page.refresh" @show="show" />
        <BudgetScopeLimits v-if="can('cost_centers.view')" scope="cost_center" :plan="shown.plan" :now="now" :refresh="page.refresh" @show="show" />
        <p v-if="isShared && (mode !== 'none' || shown.plan.budgets.length)" class="text-caption text-muted" data-testid="own-numbers">{{ t('budgets.own_numbers') }}</p>
      </template>
    </div>
  </div>
</template>
