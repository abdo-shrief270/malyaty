<script setup lang="ts">
import type { ProjectSummary } from '#layers/projects/app/types/projects'
import type { ApiData, ApiPage, Money } from '~/types/api'
import type { Budget, BudgetInput } from '../types/budgets'

// Sets a limit for a project, or changes one (`budget`, with the project's `name`).
//
//   reload   gets the newest version into `budget`: asked for when a change got no answer or was refused
const open = defineModel<boolean>('open', { default: false })
const props = withDefaults(defineProps<{ currency: string; budget?: Budget | null; name?: string; reload?: () => Promise<void> }>(), { budget: null, name: '', reload: undefined })
const emit = defineEmits<{ saved: [budget: Budget, project: ProjectSummary | null]; remove: [] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const { today } = useExchangeRates()
const form = useFormSubmit()
const stillHere = useStillHere()
const id = useId()

const fieldsOf = (budget: Budget | null) => ({
  project: null as ProjectSummary | null,
  period: budget?.period ?? 'monthly',
  amount: budget?.amount.amount ?? (null as number | null),
  from: budget?.period === 'total' ? budget.starts_on : '',
  to: budget?.period === 'total' ? (budget.ends_on ?? '') : '',
  near: (budget?.alert_thresholds ?? DEFAULT_THRESHOLDS).includes(80) as PlanSwitch,
  used: (budget?.alert_thresholds ?? DEFAULT_THRESHOLDS).includes(100) as PlanSwitch,
  carry: (budget?.rollover ?? false) as PlanSwitch,
})
type Fields = ReturnType<typeof fieldsOf>
const draft = reactive<Fields>(fieldsOf(null))
const filled = shallowRef<Fields>(fieldsOf(null))
const amountInvalid = ref(false)
const checked = ref(false)
const unsure = ref<'new' | 'change' | null>(null)
const opened = ref(0)
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    filled.value = fieldsOf(props.budget)
    Object.assign(draft, filled.value)
    amountInvalid.value = checked.value = false
    unsure.value = null
    form.clear()
    opened.value += 1
  },
  { immediate: true },
)
watch(
  () => props.budget,
  (budget) => {
    if (!budget || !open.value) return
    const now = fieldsOf(budget)
    followRecord(draft, filled.value, now)
    filled.value = now
  },
)

const isTotal = computed(() => draft.period === 'total')
const periods = computed(() => (['monthly', 'total'] as const).map((value) => ({ value, label: t(`budgets.projects.periods.${value}`) })))
const problems = computed(() => ({
  project: props.budget || draft.project ? null : t('budgets.projects.missing'),
  amount: amountInvalid.value ? t('currency.money.number') : draft.amount === null ? t('transactions.form.missing.amount') : draft.amount <= 0 ? t('transactions.form.missing.zero') : draft.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null,
  from: isTotal.value && !isDueDay(draft.from) ? t('transactions.form.missing.day') : null,
  to: !isTotal.value ? null : !isDueDay(draft.to) ? t('transactions.form.missing.day') : draft.to < draft.from ? t('budgets.projects.days_order') : null,
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !/^(scope_id|amount(\..+)?|starts_on|ends_on)$/.test(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})

const isDirty = computed(() => open.value && (amountInvalid.value || Object.keys(changedFields({ ...draft }, filled.value)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('input'))?.focus()
}

const amount = (): Money => ({ amount: draft.amount!, currency: props.currency })
const input = (): BudgetInput => ({
  scope_type: 'project',
  scope_id: draft.project!.id,
  period: draft.period,
  amount: amount(),
  rollover: !isTotal.value && draft.carry === true,
  alert_thresholds: thresholdsWith({ thresholds: [] }, draft.near, draft.used),
  ...(isTotal.value ? { starts_on: draft.from, ends_on: draft.to } : {}),
})
function changes(budget: Budget): Partial<BudgetInput> {
  const now = {
    amount: amount(),
    alert_thresholds: thresholdsWith({ thresholds: budget.alert_thresholds }, draft.near, draft.used),
    ...(isTotal.value ? { starts_on: draft.from, ends_on: draft.to } : { rollover: draft.carry === true }),
  }
  return changedFields(now, budget as unknown as typeof now)
}

/** Two limits for one project never share a day, so one that is just like this is this one. */
async function findSaved(wanted: BudgetInput): Promise<Budget | null> {
  try {
    const { data } = await api.get<ApiPage<Budget>>('/budgets', { query: { limit: 100 } })
    return (
      data.find(
        (budget) => budget.scope_id === wanted.scope_id && budget.period === wanted.period && budget.amount.amount === wanted.amount.amount && (budget.period === 'total' ? budget.starts_on === wanted.starts_on && budget.ends_on === wanted.ends_on : budgetMonthOf(budget.starts_on) === budgetMonthOf(today.value)),
      ) ?? null
    )
  } catch {
    return null
  }
}

async function send(): Promise<Budget> {
  const { budget } = props
  if (budget && !Object.keys(changes(budget)).length) return budget
  try {
    return (await (budget ? api.patch<ApiData<Budget>>(`/budgets/${budget.id}`, changes(budget)) : api.post<ApiData<Budget>>('/budgets', input()))).data
  } catch (cause) {
    if (isAnswerLost(cause) && !budget && stillHere()) {
      const saved = await findSaved(input())
      if (saved) return saved
    }
    if (isBehind(cause) && budget && stillHere()) {
      await props.reload?.()
      await nextTick()
      if (isAnswerLost(cause) && props.budget && !Object.keys(changes(props.budget)).length) return props.budget
    }
    if (isAnswerLost(cause)) unsure.value = budget ? 'change' : 'new'
    throw cause
  }
}

async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  if (Object.values(problems.value).some(Boolean)) return toFirstError()
  unsure.value = null
  const { ok, value } = await form.run(send)
  if (!stillHere()) return
  if (!ok) return toFirstError()
  open.value = false
  emit('saved', value, draft.project && { ...draft.project })
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="budget ? t('budgets.projects.edit_title', { name: isolate(name) }) : t('budgets.projects.add_title')" :description="budget && budget.period === 'monthly' ? t('budgets.projects.from_now') : undefined" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" :key="opened" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="project-limit-form" @submit.prevent="save">
      <template v-if="!budget">
        <ProjectPicker v-model="draft.project" :label="t('budgets.projects.project')" required :error="problem('project', 'scope_id')" />
        <UiSelect v-model="draft.period" name="period" :label="t('budgets.projects.period')" :options="periods" />
      </template>
      <MoneyInput v-model="draft.amount" v-model:invalid="amountInvalid" :currency="currency" :label="t(isTotal ? 'budgets.projects.amount_total' : 'budgets.projects.amount')" name="amount" required :error="problem('amount', 'amount', 'amount.amount', 'amount.currency')" />
      <div v-if="isTotal" class="grid gap-4 sm:grid-cols-2">
        <UiField v-for="side in (['from', 'to'] as const)" :key="side" v-slot="{ id: field, describedBy, invalid }" :label="t(`budgets.projects.${side}`)" required :error="problem(side, side === 'from' ? 'starts_on' : 'ends_on')">
          <input
            :id="field"
            v-model="draft[side]"
            type="date"
            :name="side"
            :min="FIRST_DUE_DAY"
            :max="LAST_DUE_DAY"
            aria-required="true"
            :aria-describedby="describedBy"
            :aria-invalid="invalid || undefined"
            class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink"
            :class="invalid ? 'border-danger' : 'border-muted/70'"
          >
        </UiField>
      </div>
      <BudgetAlerts v-model:near="draft.near" v-model:used="draft.used" v-model:carry="draft.carry" :has-carry="!isTotal" />
      <UiNotice v-if="unsure" kind="attention" data-testid="project-limit-unsure">{{ t(unsure === 'new' ? 'budgets.projects.unsure_new' : 'budgets.unsure') }}</UiNotice>
      <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton v-if="budget?.can.delete" variant="secondary" size="sm" icon="trash" class="me-auto" :disabled="form.pending.value" data-testid="project-limit-delete" @click="emit('remove')">{{ t('common.delete') }}</UiButton>
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="project-limit-save">{{ t(budget ? 'common.save' : 'budgets.projects.add') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
