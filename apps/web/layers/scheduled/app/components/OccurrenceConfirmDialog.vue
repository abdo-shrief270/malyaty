<script setup lang="ts">
import type { ApiData, Money } from '~/types/api'
import type { ConfirmInput, ScheduledOccurrence } from '../types/scheduled'

// It was paid, or it arrived: the plan is filled in, and what was different can be changed. Only that is sent.
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ occurrence: ScheduledOccurrence }>()
const emit = defineEmits<{ recorded: [occurrence: ScheduledOccurrence]; behind: [message: string] }>()

const { t, locale } = useI18n()
const { today } = useExchangeRates()
const accounts = useAccounts()
const form = useFormSubmit()
const stillHere = useStillHere()
const formId = useId()
// The day itself refuses to be recorded twice.
const sender = useOncePost({ statusSaysIt: true })

const direction = computed(() => props.occurrence.direction)
const start = computed(() => startOf(props.occurrence, today.value))
const draft = reactive({ amount: null as number | null, account: null as string | null, day: '' })
/** What the fields were filled with. */
const filled = shallowRef({ ...draft })
const amountInvalid = ref(false)
const checked = ref(false)
const dayIncomplete = ref(false)

watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    filled.value = { amount: start.value.amount.amount, account: start.value.account_id, day: start.value.occurred_on }
    Object.assign(draft, filled.value)
    amountInvalid.value = checked.value = dayIncomplete.value = false
    form.clear()
    void accounts.load()
  },
  { immediate: true },
)
watch(() => draft.day, () => (dayIncomplete.value = false))

const isDirty = computed(() => open.value && (amountInvalid.value || Object.keys(changedFields({ ...draft }, filled.value)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)

const account = computed(() => accounts.find(draft.account))
const currency = computed(() => account.value?.currency ?? start.value.amount.currency)
watch(currency, (now, before) => {
  // It moves as another amount in another currency.
  if (open.value && now !== before) draft.amount = now === start.value.amount.currency ? start.value.amount.amount : null
})
/** The item is private, and what goes into a shared account everybody sees, by its name too. */
const becomesShared = computed(() => account.value?.visibility === 'workspace' && accounts.find(props.occurrence.item.account.id)?.visibility === 'private')

const fixedPart = computed(() => fixedPartOf(props.occurrence))
const hint = computed(() => {
  const { kind, amount_is_estimate: isEstimate } = props.occurrence.item
  if (isEstimate) return t('scheduled.confirm.estimate')
  return kind === 'loan' ? t('scheduled.confirm.loan') : kind === 'card_installment' ? t(props.occurrence.interest ? 'scheduled.confirm.fee' : 'scheduled.confirm.card') : undefined
})
const { money } = usePlanText()

const problems = computed(() => ({
  amount: amountInvalid.value ? t('currency.money.number') : draft.amount === null ? t('transactions.form.missing.amount') : draft.amount <= 0 ? t('transactions.form.missing.zero') : draft.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : fixedPart.value && currency.value === fixedPart.value.currency && draft.amount < fixedPart.value.amount ? t('scheduled.confirm.less', { amount: money(fixedPart.value) }) : null,
  account: !draft.account ? t('transactions.form.missing.account') : fixedPart.value && currency.value !== fixedPart.value.currency ? t('scheduled.plan.missing.currency', { currency: currencyInText(fixedPart.value.currency, locale.value) }) : null,
  day: dayIncomplete.value || !isEntryDay(draft.day) ? t('transactions.form.missing.day') : draft.day > today.value ? t('scheduled.confirm.not_ahead') : null,
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const shownNames = ['amount', 'amount.amount', 'amount.currency', 'account_id', 'occurred_on']
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !shownNames.includes(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})

function input(): ConfirmInput {
  const amount: Money = { amount: draft.amount!, currency: currency.value }
  return {
    ...(amount.amount === start.value.amount.amount && amount.currency === start.value.amount.currency ? {} : { amount }),
    ...(draft.account === start.value.account_id ? {} : { account_id: draft.account! }),
    // Always the one on screen: midnight can pass while somebody reads.
    occurred_on: draft.day,
  }
}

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
  const { ok, value } = await form.run(async () => (await sender.post<ApiData<ScheduledOccurrence>>(`/scheduled-occurrences/${props.occurrence.id}/confirm`, input())).data)
  // Also after a lost answer: the money may have moved.
  if (!ok && sender.isLast.value) void accounts.balancesChanged()
  if (!stillHere()) return
  if (ok) return emit('recorded', value)
  if (['occurrence_not_open', 'occurrence_changed', 'transaction_is_void', 'transaction_wrong_status', 'not_found'].includes(form.errorCode.value ?? '')) return emit('behind', form.error.value!)
  return toFirstError()
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="t(`scheduled.confirm.${direction}.title`, { title: isolate(occurrence.item.title) })" :description="t('scheduled.confirm.text', { date: formatDate(occurrence.due_on, locale) })" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="formId" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="confirm-form" @submit.prevent="save">
      <MoneyInput
        :key="currency"
        v-model="draft.amount"
        v-model:invalid="amountInvalid"
        :currency="currency"
        :label="t('transactions.form.amount')"
        :hint="hint"
        name="amount"
        required
        :error="problem('amount', 'amount', 'amount.amount', 'amount.currency')"
      />
      <AccountPicker v-model="draft.account" :label="t(`dues.pay.account.${direction === 'inflow' ? 'receivable' : 'payable'}`)" required :error="problem('account', 'account_id')" />
      <UiField v-slot="{ id, describedBy, invalid }" :label="t('transactions.form.day')" :error="problem('day', 'occurred_on')" required>
        <input
          :id="id"
          v-model="draft.day"
          type="date"
          name="occurred_on"
          :min="FIRST_ENTRY_DAY"
          :max="today"
          required
          :aria-describedby="describedBy"
          :aria-invalid="invalid || undefined"
          class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink"
          :class="invalid ? 'border-danger' : 'border-muted/70'"
        >
      </UiField>
      <UiNotice v-if="becomesShared" data-testid="becomes-shared">{{ t('scheduled.confirm.shared') }}</UiNotice>
      <UiNotice v-if="sender.unsure.value" kind="attention" data-testid="confirm-unsure">{{ t('scheduled.confirm.unsure') }}</UiNotice>
      <UiNotice v-else-if="otherError" kind="danger" data-testid="confirm-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="cancel" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="formId" :loading="form.pending.value" data-testid="confirm-save">{{ t('scheduled.confirm.save') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
