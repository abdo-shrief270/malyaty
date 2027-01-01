<script setup lang="ts">
import type { ApiData, Money } from '~/types/api'
import type { ZakatCalculation, ZakatPaymentInput } from '../types/zakat'

// Zakat was paid, all of it or a part: from which account and when (POST /zakat/calculations/{id}/pay). While nothing was paid of it the
// figures still follow today, so they are kept first (POST /zakat/calculate); when they came to something else than what is on screen,
// somebody looks at it before anything is recorded.
//
//   calculation   what is paid of; null: of today's estimate
//   due           what there is to pay, as the page shows it
//   part          a part of it, so the amount is asked for
//   reload        gets the page again, and says which calculation counts now
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ calculation: ZakatCalculation | null; due: Money; part: boolean; reload: () => Promise<ZakatCalculation | null> }>()
const emit = defineEmits<{ saved: [calculation: ZakatCalculation]; changed: [] }>()

const { t, locale } = useI18n()
const { today } = useExchangeRates()
const { money } = useZakatText()
const isAlone = useIsAlone()
const accounts = useAccounts()
const lastAccount = useLastAccount()
const recorded = useRecorded()
const toasts = useToasts()
const stillHere = useStillHere()
const labels = useLabels()
const form = useFormSubmit()
// A new key for the same figures does no harm: they take the place of those before.
const keeper = useOncePost({ statusSaysIt: true })
const sender = useOncePost()
const id = useId()
const element = useTemplateRef<HTMLFormElement>('element')
const dayField = useTemplateRef<{ read: () => boolean }>('dayField')

/** What is being paid of: kept by this dialog, or before it. */
const kept = shallowRef<ZakatCalculation | null>(null)
const left = computed<Money>(() => (kept.value ? openZakat(kept.value) : props.due))
/** It came to another amount when it was kept. */
const moved = ref(false)

const fresh = () => ({ amount: null as number | null, account: lastAccount.first({ currency: props.due.currency }) ?? lastAccount.first(), day: today.value })
const draft = reactive(fresh())
const filled = shallowRef(fresh())
const invalid = ref(false)
const incomplete = ref(false)
const checked = ref(false)
const round = ref(0)
/** Currencies nobody has a rate for, as the API says. */
const missing = ref<string[]>([])
watch(open, (isOpen) => {
  if (!isOpen) return
  kept.value = props.calculation
  filled.value = fresh()
  Object.assign(draft, fresh())
  invalid.value = incomplete.value = checked.value = moved.value = false
  missing.value = []
  round.value += 1
  form.clear()
  void accounts.load()
})
watch(() => accounts.active.value.length > 0, () => {
  if (!open.value) return
  const now = fresh()
  followRecord(draft, filled.value, now)
  filled.value = now
})
watch(() => draft.day, () => (incomplete.value = false))

const account = computed(() => accounts.find(draft.account))
const currency = computed(() => account.value?.currency ?? props.due.currency)
const isForeign = computed(() => currency.value !== props.due.currency)
const asksAmount = computed(() => props.part || isForeign.value)
watch(currency, () => {
  draft.amount = null
  invalid.value = false
  round.value += 1
})
/** In a workspace with others they see it as any other expense. */
const isSeen = computed(() => !isAlone.value && account.value?.visibility === 'workspace')

const problems = computed(() => ({
  amount: !asksAmount.value
    ? null
    : invalid.value
      ? t('currency.money.number')
      : draft.amount === null
        ? t('transactions.form.missing.amount')
        : draft.amount <= 0
          ? t('transactions.form.missing.zero')
          : !isForeign.value && draft.amount > left.value.amount
            ? t('zakat.pay.over', { left: money(left.value) })
            : draft.amount > MAX_ENTRY_AMOUNT
              ? t('currency.money.large')
              : null,
  account: account.value ? null : t('transactions.form.missing.account'),
  day: incomplete.value || !isEntryDay(draft.day) ? t('transactions.form.missing.day') : draft.day > today.value ? t('worth.form.day_to_come') : null,
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const otherError = computed(() => {
  if (missing.value.length) return t('zakat.pay.no_rate', { currencies: labels.list(missing.value.map((code) => currencyInText(code, locale.value))) })
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !/^(account_id|amount(\..+)?|occurred_on)$/.test(name))
  // Without a field for it, the refusal of the amount stands on its own.
  return odd ? form.fieldError(odd) : names.some((name) => name.startsWith('amount')) && !asksAmount.value ? form.fieldError(names[0]!) : names.length ? null : form.error.value
})
const isDirty = computed(() => open.value && (invalid.value || Object.keys(changedFields({ ...draft }, filled.value)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('input'))?.focus()
}

/** The figures of today, kept. Null when they are not what somebody saw. */
async function keep(): Promise<ZakatCalculation | null> {
  const shown = left.value.amount
  const { data } = await keeper.post<ApiData<ZakatCalculation>>('/zakat/calculate')
  kept.value = data
  return openZakat(data).amount === shown ? data : null
}
async function pay(calculation: ZakatCalculation): Promise<ZakatCalculation> {
  const body: ZakatPaymentInput = { account_id: draft.account!, occurred_on: draft.day, ...(asksAmount.value ? { amount: { amount: draft.amount!, currency: currency.value } } : {}) }
  const before = new Set(calculation.payments.map((payment) => payment.id))
  try {
    return (await sender.post<ApiData<ZakatCalculation>>(`/zakat/calculations/${calculation.id}/pay`, body)).data
  } catch (cause) {
    if (isApiError(cause) && cause.fields.account_id) void accounts.refresh()
    if (isBehind(cause) && stillHere()) {
      const now = await props.reload()
      if (now?.id === calculation.id) kept.value = now
      if (sender.isLast.value && now?.id === calculation.id && now.payments.some((payment) => !before.has(payment.id) && payment.paid_on === body.occurred_on && payment.account?.id === body.account_id)) return now
    }
    throw cause
  }
}

async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  incomplete.value = dayField.value?.read() ?? false
  missing.value = []
  if (Object.values(problems.value).some(Boolean)) return toFirstError()
  moved.value = false
  const waited = kept.value?.waiting.amount ?? 0
  let sent = false
  const { ok, value } = await form.run(async () => {
    try {
      const calculation = kept.value ?? (await keep())
      // Somebody left while it was kept: nothing is recorded in the workspace they left.
      if (!calculation || !stillHere()) return null
      sent = true
      return await pay(calculation)
    } catch (cause) {
      if (isApiError(cause) && cause.is('exchange_rate_missing')) missing.value = Array.isArray(cause.details.currencies) ? cause.details.currencies.map(String) : [currency.value]
      if (isApiError(cause) && cause.is('zakat_has_payments') && stillHere()) void props.reload()
      throw cause
    }
  })
  // Also after a lost answer, and when somebody left meanwhile: the money may have moved.
  if (sent && (ok || sender.isLast.value)) recorded.balancesChanged()
  if (!stillHere()) return
  if (!ok) return toFirstError()
  if (!value) {
    moved.value = true
    emit('changed')
    return
  }
  lastAccount.remember(draft.account)
  open.value = false
  if (value.waiting.amount > waited) recorded.tell({ status: 'pending' }, 'posted')
  else toasts.success(t(value.is_paid ? 'zakat.pay.done_all' : 'zakat.pay.done', { left: money(openZakat(value)) }))
  emit('saved', value)
}
function saveAsNew(): void {
  sender.renew()
  void save()
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="t(part ? 'zakat.pay.part_title' : 'zakat.pay.title')" :description="t('zakat.pay.text')" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="zakat-form" @submit.prevent="save">
      <p class="text-body text-ink" data-testid="zakat-to-pay">{{ t(calculation ? 'zakat.pay.left' : 'zakat.pay.due', { amount: money(left) }) }}</p>
      <div class="grid items-start gap-4 sm:grid-cols-2">
        <AccountPicker v-model="draft.account" :label="t('zakat.pay.account')" required :error="problem('account', 'account_id')" data-field="account" />
        <WorthDayField ref="dayField" v-model="draft.day" :label="t('zakat.pay.day')" name="occurred_on" :max="today" required :error="problem('day', 'occurred_on')" />
        <MoneyInput
          v-if="asksAmount"
          :key="round"
          v-model="draft.amount"
          v-model:invalid="invalid"
          class="sm:col-span-2"
          :currency="currency"
          :label="t('zakat.pay.amount')"
          :hint="isForeign ? t('zakat.pay.foreign', { currency: currencyInText(currency, locale) }) : undefined"
          name="amount"
          required
          :error="problem('amount', 'amount', 'amount.amount', 'amount.currency')"
        />
      </div>
      <UiNotice v-if="isSeen" data-testid="zakat-seen">{{ t('zakat.pay.seen') }}</UiNotice>
      <UiNotice v-if="moved" kind="attention" data-testid="zakat-moved">{{ t('zakat.pay.moved', { amount: money(left) }) }}</UiNotice>
      <TransactionUnsure v-if="sender.unsure.value" :unsure="sender.unsure.value" :pending="form.pending.value" to="/app/zakat" words="zakat.pay.unsure" @again="saveAsNew" />
      <UiNotice v-if="otherError && !sender.isLast.value" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="zakat-cancel" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="zakat-save">{{ t('zakat.pay.save') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
