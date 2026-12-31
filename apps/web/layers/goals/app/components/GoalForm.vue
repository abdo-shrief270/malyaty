<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Goal, GoalInput } from '../types/goals'

// Starts a goal, or changes one (`goal`). A change sends only what is different: an account that is hidden from who changes it
// looks like none, and has to stay.
//
//   reload   gets the newest version into `goal`: asked for when a change got no answer or was refused
const props = withDefaults(defineProps<{ goal?: Goal | null; reload?: () => Promise<void> }>(), { goal: null, reload: undefined })
const emit = defineEmits<{ saved: [goal: Goal]; cancel: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can, capabilities } = useCapabilities()
const { current: workspace } = useWorkspaces()
const { today } = useExchangeRates()
const accounts = useAccounts()
const stillHere = useStillHere()
const form = useFormSubmit()

const base = computed(() => workspace.value?.base_currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')
const fieldsOf = (goal: Goal | null) => ({ name: goal?.name ?? '', amount: goal?.target.amount ?? (null as number | null), currency: goal?.target.currency ?? (base.value as string | null), day: goal?.target_on ?? '', account: goal?.account?.id ?? (null as string | null) })
type Fields = ReturnType<typeof fieldsOf>
const draft = reactive<Fields>(fieldsOf(props.goal))
const filled = shallowRef<Fields>(fieldsOf(props.goal))
watch(
  () => props.goal,
  (goal) => {
    if (!goal) return
    const now = fieldsOf(goal)
    followRecord(draft, filled.value, now)
    filled.value = now
  },
)
/** The API keeps the currency once something was put in. */
const isStarted = computed(() => !!props.goal && props.goal.saved.amount > 0)

const amountInvalid = ref(false)
const dayIncomplete = ref(false)
watch(() => draft.day, () => (dayIncomplete.value = false))
const checked = ref(false)
const problems = computed(() => ({
  name: draft.name.trim() ? null : t('goals.form.missing_name'),
  amount: amountInvalid.value ? t('currency.money.number') : draft.amount === null ? t('transactions.form.missing.amount') : draft.amount <= 0 ? t('transactions.form.missing.zero') : draft.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null,
  currency: draft.currency ? null : t('goals.form.missing_currency'),
  day: dayIncomplete.value || (draft.day && !isDueDay(draft.day)) ? t('transactions.form.missing.day') : draft.day && draft.day < today.value && draft.day !== filled.value.day ? t('goals.form.day_passed') : null,
  // Everybody sees a goal and where it is kept.
  account: draft.account !== filled.value.account && accounts.find(draft.account)?.visibility === 'private' ? t('goals.form.private_account') : null,
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value || field === 'account' ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !/^(name|target(\..+)?|target_on|account_id)$/.test(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})
const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('[type="submit"]'))?.focus()
}

// --- saving -----------------------------------------------------------------------------------------------------------------
const saved = ref(false)
const isDirty = computed(() => !saved.value && (amountInvalid.value || Object.keys(changedFields({ ...draft }, filled.value)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)
/** No answer came back: a new one may be there, a change may be made. */
const unsure = ref<'new' | 'change' | null>(null)

const input = (): GoalInput => ({ name: draft.name.trim(), target: { amount: draft.amount!, currency: draft.currency! }, target_on: draft.day || null, account_id: draft.account })
const changes = (goal: Goal): Partial<GoalInput> => changedFields(input(), { name: goal.name, target: goal.target, target_on: goal.target_on, account_id: goal.account?.id ?? null })

async function send(): Promise<Goal> {
  const { goal } = props
  if (goal && !Object.keys(changes(goal)).length) return goal
  try {
    return (await (goal ? api.patch<ApiData<Goal>>(`/goals/${goal.id}`, changes(goal)) : api.post<ApiData<Goal>>('/goals', input()))).data
  } catch (cause) {
    if (goal && isBehind(cause) && stillHere()) {
      await props.reload?.()
      await nextTick()
      // It was saved after all.
      if (isAnswerLost(cause) && props.goal && !Object.keys(changes(props.goal)).length) return props.goal
    }
    if (isAnswerLost(cause)) unsure.value = goal ? 'change' : 'new'
    throw cause
  }
}
async function save(): Promise<void> {
  if (form.pending.value || saved.value) return
  checked.value = true
  dayIncomplete.value = element.value?.querySelector<HTMLInputElement>('[name="day"]')?.validity?.badInput ?? false
  if (Object.values(problems.value).some(Boolean)) return toFirstError()
  unsure.value = null
  const { ok, value } = await form.run(send)
  if (!stillHere()) return
  if (!ok) return toFirstError()
  saved.value = true
  emit('saved', value)
}
</script>

<template>
  <form ref="element" class="flex max-w-xl flex-col gap-5" novalidate autocomplete="off" data-testid="goal-form" @submit.prevent="save">
    <UiInput v-model="draft.name" :label="t('goals.form.name')" :hint="t('goals.form.name_hint')" name="name" required autocomplete="off" :maxlength="150" :error="problem('name', 'name')" />
    <div class="grid items-start gap-5 sm:grid-cols-2">
      <MoneyInput v-model="draft.amount" v-model:invalid="amountInvalid" :currency="draft.currency ?? base" :label="t('goals.form.target')" name="amount" required :error="problem('amount', 'target', 'target.amount')" />
      <CurrencyPicker v-model="draft.currency" :label="t('goals.form.currency')" name="currency" required :disabled="isStarted" :hint="isStarted ? t('goals.form.currency_stays') : undefined" :error="problem('currency', 'target.currency')" />
    </div>
    <UiField v-slot="{ id: field, describedBy, invalid }" :label="t('goals.form.day')" :hint="t('goals.form.day_hint')" :error="problem('day', 'target_on')">
      <input
        :id="field"
        v-model="draft.day"
        type="date"
        name="day"
        :min="today"
        :max="LAST_DUE_DAY"
        :aria-describedby="describedBy"
        :aria-invalid="invalid || undefined"
        class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink"
        :class="invalid ? 'border-danger' : 'border-muted/70'"
      >
    </UiField>
    <AccountPicker v-if="can('accounts.view')" v-model="draft.account" :label="t('goals.form.account')" :hint="t('goals.form.account_hint')" :error="problem('account', 'account_id')" />

    <UiNotice v-if="unsure" kind="attention" data-testid="goal-unsure">
      {{ t(`goals.form.unsure_${unsure}`) }}
      <template v-if="unsure === 'new'" #action>
        <a :href="localePath('/app/goals')" target="_blank" class="inline-flex min-h-11 items-center rounded-nav px-1 text-button text-primary underline-offset-4 hover:underline" data-testid="look-in-list">{{ t('goals.form.look') }}</a>
      </template>
    </UiNotice>
    <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    <div class="flex flex-wrap gap-3">
      <UiButton type="submit" :loading="form.pending.value" data-testid="goal-save">{{ goal ? t('common.save') : t('goals.form.add') }}</UiButton>
      <UiButton variant="secondary" :disabled="form.pending.value" data-testid="goal-cancel" @click="$emit('cancel')">{{ t('common.cancel') }}</UiButton>
    </div>
    <UnsavedQuestion :guard="guard" />
  </form>
</template>
