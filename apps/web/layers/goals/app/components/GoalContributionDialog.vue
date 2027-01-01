<script setup lang="ts">
import type { ContributionInput, ContributionSaved, Goal } from '../types/goals'
import type { NamedTransaction } from './GoalTransactionPicker.vue'

// Notes that money was put aside for a goal. It moves none; when money really moved, the note can name the transaction.
//
//   goal      the one it is for; without it somebody chooses from `goals`
//   behind    no answer came, or the goal was changed meanwhile: what is on screen has to be asked for again
const open = defineModel<boolean>('open', { default: false })
const props = withDefaults(defineProps<{ goal?: Goal | null; goals?: Goal[] }>(), { goal: null, goals: () => [] })
const emit = defineEmits<{ saved: [goal: Goal]; behind: [] }>()

const { t } = useI18n()
const { can } = useCapabilities()
const { today } = useExchangeRates()
const { money, hint } = useGoalText()
const form = useFormSubmit()
const sender = useOncePost()
const stillHere = useStillHere()
const id = useId()

const fresh = () => ({ goal: props.goal?.id ?? (props.goals.length === 1 ? props.goals[0]!.id : ''), amount: null as number | null, day: today.value, note: '', transaction: null as NamedTransaction | null })
type Fields = ReturnType<typeof fresh>
const draft = reactive<Fields>(fresh())
const filled = shallowRef<Fields>(fresh())
const amountInvalid = ref(false)
const dayIncomplete = ref(false)
const checked = ref(false)
const round = ref(0)
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    filled.value = fresh()
    Object.assign(draft, filled.value)
    amountInvalid.value = dayIncomplete.value = checked.value = false
    form.clear()
    round.value += 1
  },
  { immediate: true },
)
watch(() => draft.day, () => (dayIncomplete.value = false))

const chosen = computed(() => props.goal ?? props.goals.find((goal) => goal.id === draft.goal) ?? null)
const currency = computed(() => chosen.value?.target.currency ?? null)
const choices = computed(() => props.goals.map((goal) => ({ value: goal.id, label: goal.name })))
watch(currency, (now, before) => {
  // It is offered by its currency.
  if (before && now !== before) draft.transaction = null
})
/** The transaction says how much and when, where nobody did. */
watch(
  () => draft.transaction,
  (transaction) => {
    if (!transaction) return
    if (draft.amount === null && !amountInvalid.value) draft.amount = transaction.amount.amount
    if (draft.day === filled.value.day && transaction.day <= today.value) draft.day = transaction.day
  },
)

const problems = computed(() => ({
  goal: chosen.value ? null : t('goals.put.missing_goal'),
  amount: amountInvalid.value ? t('currency.money.number') : draft.amount === null ? t('transactions.form.missing.amount') : draft.amount <= 0 ? t('transactions.form.missing.zero') : draft.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : draft.transaction && draft.amount > draft.transaction.amount.amount ? t('goals.put.more_than_transaction', { amount: money(draft.transaction.amount) }) : null,
  day: dayIncomplete.value || !isEntryDay(draft.day) ? t('transactions.form.missing.day') : draft.day > today.value ? t('goals.put.day_to_come') : null,
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !/^(amount(\..+)?|contributed_on|note|transaction_id)$/.test(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})

const isDirty = computed(() => open.value && (amountInvalid.value || Object.keys(changedFields({ ...draft }, filled.value)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('input, select'))?.focus()
}

const input = (): ContributionInput => ({ amount: { amount: draft.amount!, currency: currency.value! }, contributed_on: draft.day, note: draft.note.trim() || null, transaction_id: draft.transaction?.id ?? null })

async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  dayIncomplete.value = element.value?.querySelector<HTMLInputElement>('[name="day"]')?.validity?.badInput ?? false
  if (Object.values(problems.value).some(Boolean)) return toFirstError()
  const path = `/goals/${chosen.value!.id}/contributions`
  const { ok, value } = await form.run(async () => {
    try {
      return await sender.post<ContributionSaved>(path, input())
    } catch (cause) {
      if (isBehind(cause) && stillHere()) emit('behind')
      throw cause
    }
  })
  if (!stillHere()) return
  if (!ok) return toFirstError()
  open.value = false
  emit('saved', value.meta.goal)
}
function saveAsNew(): void {
  sender.renew()
  void save()
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="goal ? t('goals.put.title', { name: isolate(goal.name) }) : t('goals.put_aside')" :description="t('goals.put.text')" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" :key="round" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="contribution-form" @submit.prevent="save">
      <UiSelect v-if="!goal" v-model="draft.goal" name="goal" :label="t('goals.put.goal')" :options="choices" :placeholder="t('goals.put.choose')" required :error="problem('goal')" />
      <p v-if="chosen" class="text-body text-muted" data-testid="put-hint">{{ hint(chosen) }}</p>
      <div class="grid items-start gap-4 sm:grid-cols-2">
        <MoneyInput :key="currency ?? ''" v-model="draft.amount" v-model:invalid="amountInvalid" :currency="currency ?? 'EGP'" :label="t('goals.put.amount')" name="amount" required :error="problem('amount', 'amount', 'amount.amount', 'amount.currency')" />
        <UiField v-slot="{ id: field, describedBy, invalid }" :label="t('goals.put.day')" required :error="problem('day', 'contributed_on')">
          <input
            :id="field"
            v-model="draft.day"
            type="date"
            name="day"
            :min="FIRST_ENTRY_DAY"
            :max="today"
            aria-required="true"
            :aria-describedby="describedBy"
            :aria-invalid="invalid || undefined"
            class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink"
            :class="invalid ? 'border-danger' : 'border-muted/70'"
          >
        </UiField>
      </div>
      <UiInput v-model="draft.note" name="note" :label="t('goals.put.note')" :hint="t('goals.put.note_hint')" autocomplete="off" :maxlength="200" :error="form.fieldError('note')" />
      <GoalTransactionPicker v-if="currency && can('transactions.view')" v-model="draft.transaction" :currency="currency" :label="t('goals.put.transaction')" :hint="t('goals.put.transaction_hint')" :error="form.fieldError('transaction_id')" />
      <TransactionUnsure v-if="sender.unsure.value" :unsure="sender.unsure.value" :pending="form.pending.value" :to="chosen ? `/app/goals/${chosen.id}` : '/app/goals'" words="goals.put.unsure" @again="saveAsNew" />
      <UiNotice v-if="otherError && !sender.isLast.value" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="contribution-save">{{ t('goals.put_aside') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
