<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { CardSuggestion, CardSuggestionInput } from '../types/cards'

// What the bank took, before it is recorded: the amount was worked out, and the statement of the bank may say another.
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ accountId: string; suggestion: CardSuggestion }>()
const emit = defineEmits<{ recorded: []; behind: [message: string] }>()

const { t } = useI18n()
const { today } = useExchangeRates()
const accounts = useAccounts()
const recorded = useRecorded()
const form = useFormSubmit()
const stillHere = useStillHere()
// It is recorded once for each statement and kind.
const sender = useOncePost({ statusSaysIt: true })
const id = useId()

const fresh = () => ({ amount: props.suggestion.amount.amount as number | null, day: today.value })
const draft = reactive(fresh())
const filled = shallowRef(fresh())
const amountInvalid = ref(false)
const dayIncomplete = ref(false)
const checked = ref(false)
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    filled.value = fresh()
    Object.assign(draft, filled.value)
    amountInvalid.value = dayIncomplete.value = checked.value = false
    form.clear()
  },
  { immediate: true },
)
watch(() => draft.day, () => (dayIncomplete.value = false))

const problems = computed(() => ({
  amount: amountInvalid.value ? t('currency.money.number') : draft.amount === null ? t('transactions.form.missing.amount') : draft.amount <= 0 ? t('transactions.form.missing.zero') : draft.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null,
  day: dayIncomplete.value || !isEntryDay(draft.day) ? t('transactions.form.missing.day') : draft.day > today.value ? t('cards.not_ahead') : null,
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !/^(amount(\..+)?|occurred_on)$/.test(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})
const isDirty = computed(() => open.value && (amountInvalid.value || Object.keys(changedFields({ ...draft }, filled.value)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)

const input = (): CardSuggestionInput => ({
  kind: props.suggestion.kind,
  statement_id: props.suggestion.statement_id,
  ...(draft.amount === props.suggestion.amount.amount ? {} : { amount: { ...props.suggestion.amount, amount: draft.amount! } }),
  occurred_on: draft.day,
})

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
}
async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  dayIncomplete.value = element.value?.querySelector<HTMLInputElement>('[name="occurred_on"]')?.validity?.badInput ?? false
  if (Object.values(problems.value).some(Boolean)) return toFirstError()
  const { ok, value } = await form.run(async () => (await sender.post<ApiData<{ transaction_id: string; status: 'posted' | 'pending' }>>(`/accounts/${props.accountId}/card/suggestions`, input())).data)
  if (ok || sender.isLast.value) void accounts.balancesChanged()
  if (!stillHere()) return
  if (ok) {
    recorded.tell({ status: value.status }, 'posted')
    return emit('recorded')
  }
  if (['suggestion_gone', 'not_found'].includes(form.errorCode.value ?? '')) return emit('behind', form.error.value!)
  return toFirstError()
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="t(`cards.fee.title.${suggestion.kind}`)" :description="t('cards.fee.text')" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="fee-form" @submit.prevent="save">
      <MoneyInput v-model="draft.amount" v-model:invalid="amountInvalid" :currency="suggestion.amount.currency" :label="t('cards.fee.amount')" name="amount" required :error="problem('amount', 'amount', 'amount.amount', 'amount.currency')" />
      <CardDayField v-model="draft.day" :label="t('transactions.form.day')" name="occurred_on" :max="today" :error="problem('day', 'occurred_on')" />
      <UiNotice v-if="sender.unsure.value" kind="attention" data-testid="fee-unsure">{{ t('cards.fee.unsure') }}</UiNotice>
      <UiNotice v-else-if="otherError" kind="danger" data-testid="fee-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="cancel" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="fee-save">{{ t('cards.suggestions.record') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
