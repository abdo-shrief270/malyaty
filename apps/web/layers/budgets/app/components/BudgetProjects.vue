<script setup lang="ts">
import type { ProjectSummary } from '#layers/projects/app/types/projects'
import type { Budget, BudgetMonthOf, BudgetStatus } from '../types/budgets'

// The limits of projects in a month. They work beside every way to plan. What somebody may do with one is in its `can`.
//
//   refresh   asks for the month again after a change
//   show      the limit that was just set begins in a later month: go there
const props = defineProps<{ plan: BudgetStatus; now: string; refresh: () => Promise<void> }>()
const emit = defineEmits<{ show: [month: string] }>()

const { t, locale } = useI18n()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const stillHere = useStillHere()
const links = useBudgetLinks()

const limits = computed(() => props.plan.budgets.filter(({ budget }) => budget.scope_type === 'project'))
const names = useProjectNames(() => limits.value.map(({ budget }) => budget.scope_id))
const nameOf = (budget: Budget): string => names.nameOf(budget.scope_id) ?? t('budgets.projects.unnamed')
/** A change counts from the current month on, so an earlier one is only there to look at. */
const isPast = computed(() => props.plan.month < props.now)
const canAdd = computed(() => can('budgets.create') && !isPast.value)
const isShown = computed(() => limits.value.length > 0 || canAdd.value)

const daysOf = ({ period, starts_on: from, ends_on: to }: Budget) => (period === 'total' ? { from, to: to ?? from } : budgetMonthDays(props.plan.month))
const linkOf = ({ budget }: BudgetMonthOf): string | undefined => (props.plan.month > props.now ? undefined : links.spent({ project: budget.scope_id }, daysOf(budget)))
const noteOf = ({ budget }: BudgetMonthOf): string => (budget.period === 'total' ? formatDays(daysOf(budget), locale.value) : t('budgets.projects.periods.monthly'))
const mayOpen = ({ budget }: BudgetMonthOf): boolean => !isPast.value && (budget.can.update || budget.can.delete)

// --- the form -----------------------------------------------------------------------------------------------------------
const formOpen = ref(false)
const formFor = ref<string | null>(null)
const edited = computed(() => limits.value.find(({ budget }) => budget.id === formFor.value)?.budget ?? null)
function openForm(budget: Budget | null): void {
  formFor.value = budget?.id ?? null
  formOpen.value = true
}
const holdFocus = (isOpen: boolean): void => {
  if (!isOpen) void keepFocusOn('[data-testid="add-project-limit"]', '[data-testid="month-before"]')
}
watch(formOpen, holdFocus)
async function onSaved(budget: Budget, project: ProjectSummary | null): Promise<void> {
  if (project) names.know(project)
  toasts.success(t(formFor.value ? 'common.saved' : 'budgets.projects.added'))
  const { from, to } = daysOf(budget)
  // One for other days than those on screen would seem to be lost.
  if (!formFor.value && budget.period === 'total' && (budgetMonthOf(from) > props.plan.month || budgetMonthOf(to) < props.plan.month)) {
    const month = budgetMonthOf(budgetMonthOf(from) > props.plan.month ? from : to)
    if (month <= addBudgetMonths(props.now, BUDGET_MONTHS_AHEAD)) return emit('show', month)
  }
  await props.refresh()
}

// --- it goes ------------------------------------------------------------------------------------------------------------
const askOpen = ref(false)
const asked = shallowRef<Budget | null>(null)
const removing = useFormSubmit()
function ask(): void {
  asked.value = edited.value
  formOpen.value = false
  removing.clear()
  askOpen.value = true
}
watch(askOpen, holdFocus)
async function remove(): Promise<void> {
  const budget = asked.value
  if (!budget) return
  const { ok } = await removing.run(async () => {
    try {
      await api.delete(`/budgets/${budget.id}`)
    } catch (cause) {
      if (isGone(cause)) return
      if (isBehind(cause) && stillHere()) {
        await props.refresh()
        if (isAnswerLost(cause) && !limits.value.some((item) => item.budget.id === budget.id)) return
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  askOpen.value = false
  toasts.success(t('budgets.projects.removed'))
  await props.refresh()
}
</script>

<template>
  <UiCard v-if="isShown" :title="t('budgets.projects.title')" data-testid="project-limits">
    <template v-if="canAdd" #action>
      <UiButton variant="link" class="-my-1" data-testid="add-project-limit" @click="openForm(null)">{{ t('budgets.projects.add_title') }}</UiButton>
    </template>
    <p v-if="!limits.length" class="text-body text-muted" data-testid="project-limits-empty">{{ t('budgets.projects.empty') }}</p>
    <ul v-else class="divide-y divide-line">
      <BudgetRow v-for="item in limits" :key="item.budget.id" :name="nameOf(item.budget)" :usage="item" :passed="item.thresholds_passed" :note="noteOf(item)" :to="linkOf(item)" :data-budget-id="item.budget.id">
        <template #icon>
          <span class="inline-flex size-10 shrink-0 items-center justify-center rounded-full bg-ground text-primary-strong" aria-hidden="true"><UiIcon name="folder" :size="20" /></span>
        </template>
        <template v-if="mayOpen(item)" #end>
          <UiIconButton icon="pencil" :label="t('budgets.projects.change', { name: isolate(nameOf(item.budget)) })" data-testid="project-limit-open" @click="openForm(item.budget)" />
        </template>
      </BudgetRow>
    </ul>
    <p v-if="names.failed.value" class="mt-2 text-caption text-muted">{{ t('budgets.projects.names_failed') }}</p>
    <BudgetProjectDialog v-model:open="formOpen" :currency="plan.expense.currency" :budget="edited" :name="edited ? nameOf(edited) : ''" :reload="refresh" @saved="onSaved" @remove="ask" />
    <UiConfirmDialog v-model:open="askOpen" :title="t('budgets.projects.remove_title')" :message="t('budgets.projects.remove_text')" :confirm-label="t('common.delete')" danger :pending="removing.pending.value" :error="removing.error.value" @confirm="remove" />
  </UiCard>
</template>
