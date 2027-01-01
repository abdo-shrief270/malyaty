<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { ScheduledItem, SchedulePlan, SettleInput } from '../types/scheduled'

// All that is left of a loan or of instalments is paid at once: what it costs today is filled in, and what the bank or the shop really
// took can be written. The item itself refuses to be settled twice.
//
//   settled   it is done, with the item as it is now
//   behind    somebody else decided first, or it cannot be done like this: what is on screen has to be asked for again
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ item: ScheduledItem; plan: SchedulePlan }>()
const emit = defineEmits<{ settled: [item: ScheduledItem]; behind: [message: string] }>()

const { t, locale } = useI18n()
const { today } = useExchangeRates()
const accounts = useAccounts()
const { money } = usePlanText()
const form = useFormSubmit()
const stillHere = useStillHere()
const sender = useOncePost({ statusSaysIt: true })
const id = useId()

const cost = computed(() => props.plan.to_settle ?? props.plan.left)
const fresh = () => ({ amount: cost.value.amount as number | null, account: props.item.account.id as string | null, day: today.value })
const draft = reactive(fresh())
const filled = shallowRef(fresh())
const amountInvalid = ref(false)
const dayIncomplete = ref(false)
const checked = ref(false)
watch(open, (isOpen) => {
  if (!isOpen) return
  filled.value = fresh()
  Object.assign(draft, filled.value)
  amountInvalid.value = dayIncomplete.value = checked.value = false
  form.clear()
  void accounts.load()
})
watch(() => draft.day, () => (dayIncomplete.value = false))

const currency = computed(() => props.plan.left.currency)
const way = computed(() => props.item.direction)
/** The item is private, and what goes into a shared account everybody sees, by its name too. */
const becomesShared = computed(() => props.item.visibility === 'private' && accounts.find(draft.account)?.visibility === 'workspace')
const problems = computed(() => ({
  amount: amountInvalid.value ? t('currency.money.number') : draft.amount === null ? t('transactions.form.missing.amount') : draft.amount <= 0 ? t('transactions.form.missing.zero') : draft.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null,
  account: !draft.account ? t('transactions.form.missing.account') : (accounts.find(draft.account)?.currency ?? currency.value) !== currency.value ? t('scheduled.plan.missing.currency', { currency: currencyInText(currency.value, locale.value) }) : null,
  day: dayIncomplete.value || !isEntryDay(draft.day) ? t('transactions.form.missing.day') : draft.day > today.value ? t('scheduled.confirm.not_ahead') : null,
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !/^(amount(\..+)?|account_id|occurred_on)$/.test(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})
const text = computed(() => {
  const isLoan = props.item.kind === 'loan'
  const left = t(isLoan ? `scheduled.settle.text_loan.${way.value}` : 'scheduled.settle.text', { amount: money(props.plan.left) })
  // No part of the debt: interest of payments whose day has come, or the fee of the bank.
  const extra = cost.value.amount - props.plan.left.amount
  return extra > 0 ? `${left} ${t(isLoan ? 'scheduled.settle.with_interest' : 'scheduled.settle.with_fee', { extra: money({ ...cost.value, amount: extra }), amount: money(cost.value) })}` : left
})
const isDirty = computed(() => open.value && (amountInvalid.value || Object.keys(changedFields({ ...draft }, filled.value)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)

const input = (): SettleInput => ({
  // Always the one on screen: what it costs is another tomorrow.
  amount: { amount: draft.amount!, currency: currency.value },
  ...(draft.account === props.item.account.id ? {} : { account_id: draft.account! }),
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
  const { ok, value } = await form.run(async () => (await sender.post<ApiData<ScheduledItem>>(`/scheduled-items/${props.item.id}/early-settle`, input())).data)
  if (ok || sender.isLast.value) void accounts.balancesChanged()
  if (!stillHere()) return
  if (ok) return emit('settled', value)
  if (['nothing_to_settle', 'occurrence_changed', 'transaction_is_void', 'transaction_wrong_status', 'not_found'].includes(form.errorCode.value ?? '')) return emit('behind', form.error.value!)
  return toFirstError()
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="t(`scheduled.settle.title.${way}`, { title: isolate(item.title) })" :description="text" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="settle-form" @submit.prevent="save">
      <MoneyInput v-model="draft.amount" v-model:invalid="amountInvalid" :currency="currency" :label="t(`scheduled.settle.amount.${way}`)" :hint="item.kind === 'installment' ? undefined : t(item.kind === 'loan' ? 'scheduled.settle.amount_hint' : 'scheduled.settle.amount_hint_card')" name="amount" required :error="problem('amount', 'amount', 'amount.amount', 'amount.currency')" />
      <AccountPicker v-model="draft.account" :label="t(`scheduled.form.account.${way}`)" required :error="problem('account', 'account_id')" />
      <UiField v-slot="{ id: field, describedBy, invalid }" :label="t('transactions.form.day')" :error="problem('day', 'occurred_on')" required>
        <input
          :id="field"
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
      <UiNotice v-if="sender.unsure.value" kind="attention" data-testid="settle-unsure">{{ t('scheduled.confirm.unsure') }}</UiNotice>
      <UiNotice v-else-if="otherError" kind="danger" data-testid="settle-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="cancel" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="settle-save">{{ t('scheduled.confirm.save') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
