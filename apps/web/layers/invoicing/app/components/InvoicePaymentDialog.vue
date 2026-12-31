<script setup lang="ts">
import type { TypedRate } from '#layers/transactions/app/types/transactions'
import type { DuePaymentToRecord, InvoicePaid, InvoiceWithItems } from '../types/invoicing'

// The client paid, all of it or a part (POST /invoices/{id}/pay): how much, into which account, when. As the payment of an
// amount owed (DuePaymentForm.vue), with less to choose.
//
//   reload   gets the newest version into `invoice`: asked for when a payment got no answer or was refused
//   behind   it takes no payment any more; the message says why
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ invoice: InvoiceWithItems; reload: () => Promise<void> }>()
const emit = defineEmits<{ saved: [invoice: InvoiceWithItems]; behind: [message: string] }>()

const { t, locale } = useI18n()
const { can, capabilities } = useCapabilities()
const { current: workspace } = useWorkspaces()
const { user } = useSession()
const { today } = useExchangeRates()
const { money } = useWorkText()
const accounts = useAccounts()
const lastAccount = useLastAccount()
const recorded = useRecorded()
const toasts = useToasts()
const stillHere = useStillHere()
const form = useFormSubmit()
const sender = useOncePost()
const id = useId()
const element = useTemplateRef<HTMLFormElement>('element')

const currency = computed(() => props.invoice.currency)
const base = computed(() => workspace.value?.base_currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')
const left = computed(() => leftOf(props.invoice))

const fresh = () => ({ amount: left.value.amount as number | null, account: lastAccount.first({ currency: currency.value }) ?? lastAccount.first(), paid: null as number | null, day: today.value, category: null as string | null })
const draft = reactive(fresh())
const filled = shallowRef(fresh())
const rate = ref<TypedRate | null>(null)
const invalid = reactive({ amount: false, paid: false, rate: false })
const checked = ref(false)
/** The API has no rate for this currency and day. */
const missingFor = ref('')
/** A new one each time it opens: the fields start over. */
const round = ref(0)
watch(open, (isOpen) => {
  if (!isOpen) return
  filled.value = fresh()
  Object.assign(draft, fresh())
  rate.value = null
  Object.assign(invalid, { amount: false, paid: false, rate: false })
  checked.value = false
  round.value += 1
  form.clear()
  void accounts.load()
})
watch([left, today, () => accounts.active.value.length > 0], () => {
  if (!open.value) return
  const now = fresh()
  followRecord(draft, filled.value, now)
  filled.value = now
})

const account = computed(() => accounts.find(draft.account))
const accountCurrency = computed(() => account.value?.currency ?? null)
const asksPaid = computed(() => !!accountCurrency.value && accountCurrency.value !== currency.value)
const takesRate = computed(() => !!accountCurrency.value && accountCurrency.value !== base.value)
const rateKey = computed(() => `${accountCurrency.value} ${draft.day}`)
watch(accountCurrency, () => {
  draft.paid = rate.value = null
  invalid.paid = invalid.rate = false
})
const dayIncomplete = ref(false)
watch(() => draft.day, () => (dayIncomplete.value = false))
const isAhead = computed(() => isEntryDay(draft.day) && draft.day > today.value)

function ofAmount(amount: number | null, isInvalid: boolean): string | null {
  if (isInvalid) return t('currency.money.number')
  if (amount === null) return t('transactions.form.missing.amount')
  if (amount <= 0) return t('transactions.form.missing.zero')
  return amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null
}
const isOver = computed(() => !invalid.amount && (draft.amount ?? 0) > left.value.amount)
const overText = computed(() => (isOver.value ? t('invoices.pay.over', { left: money(left.value) }) : null))
const problems = computed(() => ({
  amount: ofAmount(draft.amount, invalid.amount) ?? overText.value,
  account: account.value ? null : t('transactions.form.missing.account'),
  paid: asksPaid.value ? ofAmount(draft.paid, invalid.paid) : null,
  day: dayIncomplete.value || !isEntryDay(draft.day) ? t('transactions.form.missing.day') : null,
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const shownNames = /^(account_id|amount(\..+)?|paid(\..+)?|occurred_on|category_id|fx_typed(\..+)?)$/
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !shownNames.test(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('input'))?.focus()
}

const isDirty = computed(() => open.value && (Object.values(invalid).some(Boolean) || !!rate.value || Object.keys(changedFields({ ...draft }, filled.value)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)

const input = (): DuePaymentToRecord => ({
  account_id: draft.account!,
  amount: { amount: draft.amount!, currency: currency.value },
  ...(asksPaid.value ? { paid: { amount: draft.paid!, currency: accountCurrency.value! } } : {}),
  occurred_on: draft.day,
  ...(draft.category ? { category_id: draft.category } : {}),
  ...(takesRate.value && rate.value ? { fx_typed: rate.value } : {}),
  // A day to come cannot be recorded as done.
  status: isAhead.value ? 'pending' : 'posted',
})

async function send(): Promise<{ invoice: InvoiceWithItems; status?: string }> {
  const body = input()
  const key = rateKey.value
  const before = new Set(props.invoice.payments.map((payment) => payment.id))
  try {
    const { data, meta } = await sender.post<InvoicePaid>(`/invoices/${props.invoice.id}/pay`, body)
    return { invoice: data, status: data.payments.find((payment) => payment.id === meta.payment_id)?.status }
  } catch (cause) {
    if (isApiError(cause) && cause.is('exchange_rate_missing')) missingFor.value = key
    if (isApiError(cause) && cause.fields.account_id) void accounts.refresh()
    if (isBehind(cause) && stillHere()) {
      await props.reload()
      await nextTick()
      const sent = sender.isLast.value
        ? props.invoice.payments.find((payment) => !before.has(payment.id) && payment.status !== 'void' && payment.created_by?.id === user.value?.id && payment.occurred_on === body.occurred_on && payment.amount.amount === body.amount.amount)
        : undefined
      if (sent) return { invoice: props.invoice, status: sent.status }
    }
    throw cause
  }
}

async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  dayIncomplete.value = element.value?.querySelector<HTMLInputElement>('[name="occurred_on"]')?.validity?.badInput ?? false
  if (Object.values(problems.value).some(Boolean) || (takesRate.value && invalid.rate)) return toFirstError()
  const amount = { amount: draft.amount!, currency: currency.value }
  const asked = isAhead.value ? 'pending' : 'posted'
  const { ok, value } = await form.run(send)
  // Also after a lost answer, and when somebody left meanwhile: the money may have moved.
  if (ok || sender.isLast.value) recorded.balancesChanged()
  if (!stillHere()) return
  if (!ok) {
    if (props.invoice.can.pay) return toFirstError()
    const message = form.error.value ?? ''
    open.value = false
    return emit('behind', message)
  }
  lastAccount.remember(draft.account)
  open.value = false
  if (value.status === asked && asked === 'posted') toasts.success(t('invoices.pay.done', { amount: money(amount) }))
  else recorded.tell({ status: (value.status ?? asked) as 'pending' }, asked)
  emit('saved', value.invoice)
}
function saveAsNew(): void {
  sender.renew()
  void save()
}
const about = computed(() => `${isolate(props.invoice.number)} · ${isolate(props.invoice.contact.name)}`)
const action = computed(() => (draft.amount && draft.amount > 0 && !invalid.amount ? t('invoices.pay.record', { amount: money({ amount: draft.amount, currency: currency.value }) }) : t('invoices.pay.record_none')))
</script>

<template>
  <GuardedDialog v-model:open="open" :title="t('invoices.one.pay')" :description="about" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" ref="element" class="flex flex-col gap-[14px]" novalidate autocomplete="off" data-testid="payment-form" @submit.prevent="save">
      <div class="grid items-start gap-[14px] sm:grid-cols-2">
        <MoneyInput
          :key="round"
          v-model="draft.amount"
          v-model:invalid="invalid.amount"
          :currency="currency"
          :label="t('invoices.pay.amount')"
          :hint="draft.amount === left.amount ? t('invoices.pay.hint') : undefined"
          name="amount"
          required
          :error="overText ?? problem('amount', 'amount', 'amount.amount', 'amount.currency')"
        />
        <AccountPicker v-model="draft.account" :label="t('invoices.pay.account')" required :error="problem('account', 'account_id')" />
        <MoneyInput
          v-if="asksPaid"
          :key="accountCurrency!"
          v-model="draft.paid"
          v-model:invalid="invalid.paid"
          class="sm:col-span-2"
          :currency="accountCurrency!"
          :label="t('invoices.pay.paid')"
          :hint="t('invoices.pay.paid_hint', { currency: currencyInText(accountCurrency!, locale) })"
          name="paid"
          required
          :error="problem('paid', 'paid', 'paid.amount', 'paid.currency')"
        />
        <TransactionRate
          v-if="takesRate"
          :key="`rate-${accountCurrency}`"
          v-model="rate"
          v-model:invalid="invalid.rate"
          class="sm:col-span-2"
          :currency="accountCurrency!"
          :base="base"
          :day="draft.day"
          :needed="missingFor === rateKey"
          :checked="checked"
          :error="['fx_typed', 'fx_typed.rate', 'fx_typed.per'].map((name) => form.fieldError(name)).find(Boolean)"
        />
        <UiField v-slot="{ id: field, describedBy, invalid: isWrong }" :label="t('invoices.pay.when')" :error="problem('day', 'occurred_on')" required>
          <input
            :id="field"
            v-model="draft.day"
            type="date"
            name="occurred_on"
            :min="FIRST_ENTRY_DAY"
            :max="LAST_ENTRY_DAY"
            required
            :aria-describedby="describedBy"
            :aria-invalid="isWrong || undefined"
            class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink"
            :class="isWrong ? 'border-danger' : 'border-muted/70'"
          >
        </UiField>
        <CategoryPicker v-if="can('categories.view')" v-model="draft.category" kind="income" :label="t('invoices.pay.category')" :error="form.fieldError('category_id')" />
      </div>
      <UiNotice v-if="isAhead" data-testid="ahead">{{ t('invoices.pay.ahead') }}</UiNotice>
      <TransactionUnsure v-if="sender.unsure.value" :unsure="sender.unsure.value" :pending="form.pending.value" :to="`/app/invoices/${invoice.id}`" words="invoices.unsure.pay" @again="saveAsNew" />
      <UiNotice v-if="otherError && !sender.isLast.value" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="payment-cancel" @click="close">{{ t('invoices.pay.not_now') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="payment-save">{{ action }}</UiButton>
    </template>
  </GuardedDialog>
</template>
