<script setup lang="ts">
import type { Transaction, TypedRate } from '#layers/transactions/app/types/transactions'
import type { Money } from '~/types/api'
import type { Due, DuePayment, DuePaymentToLink, DuePaymentToRecord, DueSettled } from '../types/contacts'

// Pays a due, all of it or a part: with a payment that is recorded now, or with a transaction that is there already. What
// is typed for the one stays while somebody looks at the other.
//
//   reload   gets the newest version into `due`: asked for when a payment got no answer or was refused
//   closed   the newest version takes no payment any more, and nothing here is on its way
const props = defineProps<{ due: Due; reload: () => Promise<void> }>()
const emit = defineEmits<{ saved: [due: Due, payment: DuePayment, how: 'now' | 'recorded']; closed: []; cancel: [] }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const { user } = useSession()
const { can, capabilities } = useCapabilities()
const { current: workspace } = useWorkspaces()
const { today } = useExchangeRates()
const accounts = useAccounts()
const lastAccount = useLastAccount()
const recorded = useRecorded()
const stillHere = useStillHere()
const form = useFormSubmit()
const sender = useOncePost()

const isIncoming = computed(() => props.due.direction === 'receivable')
const base = computed(() => workspace.value?.base_currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')
const left = computed(() => leftOf(props.due))
const owedText = useOwedText()
const inWords = ({ amount, currency }: Money): string => isolate(formatMoney(amount, currency, locale.value))

const mode = ref<'now' | 'recorded'>('now')
const checked = ref(false)
/** Why the last one was refused, where that takes more than a sentence. */
const refusal = shallowRef<{ code: string; left: Money | null } | null>(null)
function forget(): void {
  checked.value = false
  refusal.value = null
  form.clear()
}
watch(mode, forget)

// --- recorded now -----------------------------------------------------------------------------------------------------
const draft = reactive({ amount: left.value.amount as number | null, account: null as string | null, paid: null as number | null, day: today.value, category: null as string | null, note: '' })
const invalid = reactive({ amount: false, paid: false, rate: false, linked: false })
let filled = { amount: left.value.amount, day: today.value }

watch(left, (now) => {
  if (draft.amount === filled.amount) draft.amount = now.amount
  filled = { ...filled, amount: now.amount }
})
// Which day it is in the workspace is the API's to say, and it can take a moment.
watch(today, (now) => {
  if (draft.day === filled.day) draft.day = now
  filled = { ...filled, day: now }
})
// The account somebody recorded in last, of those in this currency: money in another one moves as another amount.
watch(
  () => accounts.active.value.length > 0,
  (isThere) => {
    if (isThere && !draft.account) draft.account = lastAccount.first({ currency: props.due.amount.currency }) ?? lastAccount.first()
  },
  { immediate: true },
)
onMounted(() => void accounts.load())

const account = computed(() => accounts.find(draft.account))
const accountCurrency = computed(() => account.value?.currency ?? null)
/** What is paid back is neither income nor spending: the API has a category of its own for it. */
const isApart = computed(() => props.due.kind === 'loan' || props.due.kind === 'shared_expense')
const asksPaid = computed(() => !!accountCurrency.value && accountCurrency.value !== props.due.amount.currency)
const takesRate = computed(() => !!accountCurrency.value && accountCurrency.value !== base.value)
const rate = ref<TypedRate | null>(null)
/** The API has no rate for this currency and day. */
const missingFor = ref('')
const rateKey = computed(() => `${accountCurrency.value} ${draft.day}`)
const emptied = ref(false)
watch(accountCurrency, (now, before) => {
  if (!now || now === before) return
  emptied.value = draft.paid !== null || invalid.paid
  draft.paid = rate.value = null
  // The fields start over with the currency, and say nothing about it themselves.
  invalid.paid = invalid.rate = false
})
const cost = computed(() => (asksPaid.value && draft.amount && draft.paid ? unitCost({ amount: draft.amount, currency: props.due.amount.currency }, { amount: draft.paid, currency: accountCurrency.value! }) : null))

const dayIncomplete = ref(false)
watch(() => draft.day, () => (dayIncomplete.value = false))
const isAhead = computed(() => isEntryDay(draft.day) && draft.day > today.value)

// --- recorded already ---------------------------------------------------------------------------------------------------
const chosen = shallowRef<Transaction | null>(null)
const linked = ref<number | null>(null)
watch(chosen, (now, before) => {
  // What was typed was about the one before.
  if (now?.id !== before?.id) {
    linked.value = null
    invalid.linked = false
  }
  forget()
})
const asksWorth = computed(() => !!chosen.value && chosen.value.amount.currency !== props.due.amount.currency)

/** Everybody who may see what is owed sees the payment; there is nobody else in the workspace of one person. */
const isAlone = computed(() => capabilities.value?.workspace.type === 'personal' && capabilities.value.limits.members?.used === 1)
const isPrivate = computed(() => !isAlone.value && (mode.value === 'now' ? account.value : chosen.value)?.visibility === 'private')

// --- what is wrong --------------------------------------------------------------------------------------------------------
function ofAmount(amount: number | null, isInvalid: boolean, most: Money | null = null): string | null {
  // <MoneyInput> says itself what is wrong with what is typed, but not while somebody is still in the field.
  if (isInvalid) return t('currency.money.number')
  if (amount === null) return t('transactions.form.missing.amount')
  if (amount <= 0) return t('transactions.form.missing.zero')
  if (most && amount > most.amount) return t('dues.pay.over', { left: inWords(most) })
  return amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null
}
type Field = 'amount' | 'account' | 'paid' | 'day' | 'transaction'
const problems = computed<Partial<Record<Field, string | null>>>(() =>
  mode.value === 'now'
    ? {
        amount: ofAmount(draft.amount, invalid.amount, left.value),
        account: account.value ? null : t('transactions.form.missing.account'),
        paid: asksPaid.value ? ofAmount(draft.paid, invalid.paid) : null,
        day: dayIncomplete.value || !isEntryDay(draft.day) ? t('transactions.form.missing.day') : null,
      }
    : {
        transaction: chosen.value ? null : t('dues.link.missing'),
        amount: linked.value === null && !invalid.linked && !asksWorth.value ? null : ofAmount(linked.value, invalid.linked, left.value),
      },
)
const hasInvalid = computed(() => (mode.value === 'now' ? invalid.amount || (asksPaid.value && invalid.paid) || (takesRate.value && invalid.rate) : invalid.linked))
const problem = (field: Field): string | null => (checked.value ? (problems.value[field] ?? null) : null)
const ofFields = (...names: string[]): string | undefined => names.map((name) => form.fieldError(name)).find(Boolean)

/** More than is left is said at once, while it is typed. */
const isOver = computed(() => !invalid.amount && draft.amount !== null && draft.amount > left.value.amount)
const amountError = computed(() => {
  const own = problem('amount') ?? (mode.value === 'now' && isOver.value ? t('dues.pay.over', { left: inWords(left.value) }) : null)
  if (own) return own
  if (form.errorCode.value === 'due_currency_mismatch') return form.error.value
  if (refusal.value?.code === 'transaction_over_used' && linked.value !== null && refusal.value.left?.amount) return t('dues.link.over', { left: inWords(refusal.value.left) })
  return ofFields('amount', 'amount.amount', 'amount.currency')
})
const choiceError = computed(() => {
  if (problem('transaction')) return problem('transaction')
  if (form.errorCode.value === 'transaction_already_linked') return form.error.value
  if (refusal.value?.code === 'transaction_over_used' && (linked.value === null || !refusal.value.left?.amount)) return form.error.value
  return ofFields('transaction_id')
})
/** What stays owed, while the amount is typed. */
const stays = computed(() => {
  if (invalid.amount || !draft.amount || draft.amount <= 0 || isOver.value) return null
  return owedText(owedAfter(props.due, draft.amount, !isAhead.value), 'after')
})

/** Fields the API can name; an error about any other shows on its own. */
const shown = /^(account_id|amount(\..+)?|paid(\..+)?|occurred_on|category_id|description|fx_typed(\..+)?|transaction_id)$/
const inPlace = ['due_over_settled', 'due_currency_mismatch', 'transaction_over_used', 'transaction_already_linked']
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !shown.test(name))
  if (odd) return form.fieldError(odd)
  return names.length || inPlace.includes(form.errorCode.value ?? '') ? null : form.error.value
})

const element = useTemplateRef<HTMLFormElement>('element')
const pane = (): HTMLElement | null => element.value?.querySelector<HTMLElement>(`[data-pane="${mode.value}"]`) ?? null
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = pane()?.querySelector<HTMLElement>('[aria-invalid="true"]')
  // The button was off while it was sent, and lost the focus.
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('[type="submit"]'))?.focus()
}

// --- saving -----------------------------------------------------------------------------------------------------------------
const saved = ref(false)
const isDirty = computed(
  () => !saved.value && (draft.amount !== filled.amount || draft.paid !== null || draft.day !== filled.day || !!draft.category || !!draft.note.trim() || !!rate.value || Object.values(invalid).some(Boolean) || !!chosen.value || linked.value !== null),
)
const guard = useUnsavedGuard(() => isDirty.value)

const money = (amount: number): Money => ({ amount, currency: props.due.amount.currency })
function input(): DuePaymentToRecord | DuePaymentToLink {
  if (mode.value === 'recorded') return { transaction_id: chosen.value!.id, ...(linked.value === null ? {} : { amount: money(linked.value) }) }
  return {
    account_id: draft.account!,
    amount: money(draft.amount!),
    ...(asksPaid.value ? { paid: { amount: draft.paid!, currency: accountCurrency.value! } } : {}),
    occurred_on: draft.day,
    ...(draft.category ? { category_id: draft.category } : {}),
    ...(draft.note.trim() ? { description: draft.note.trim() } : {}),
    ...(takesRate.value && rate.value ? { fx_typed: rate.value } : {}),
    // A day to come cannot be recorded as done.
    status: isAhead.value ? 'pending' : 'posted',
  }
}

/** Among those that were not there before: the one that was sent, which got no answer. */
function findSent(body: DuePaymentToRecord | DuePaymentToLink, before: Set<string>): DuePayment | undefined {
  return props.due.payments?.find((payment) => {
    if (before.has(payment.id) || payment.status === 'void') return false
    if ('transaction_id' in body) return payment.transaction_id === body.transaction_id
    return payment.created_by?.id === user.value?.id && payment.occurred_on === body.occurred_on && payment.amount.amount === body.amount.amount
  })
}

async function send(): Promise<{ due: Due; payment: DuePayment }> {
  const body = input()
  const key = rateKey.value
  const before = new Set(props.due.payments?.map((payment) => payment.id))
  try {
    const { data, meta } = await sender.post<DueSettled>(`/dues/${props.due.id}/settle`, body)
    return { due: data, payment: data.payments!.find((payment) => payment.id === meta.payment_id)! }
  } catch (cause) {
    if (isApiError(cause)) {
      if (cause.is('exchange_rate_missing')) missingFor.value = key
      refusal.value = { code: cause.code, left: (cause.details.remaining as Money | undefined) ?? null }
      if (cause.fields.account_id) void accounts.refresh()
    }
    if ((isBehind(cause) || (isApiError(cause) && cause.is('due_currency_mismatch'))) && stillHere()) {
      await props.reload()
      await nextTick()
      const sent = sender.isLast.value ? findSent(body, before) : undefined
      if (sent) return { due: props.due, payment: sent }
    }
    throw cause
  }
}

async function save(): Promise<void> {
  if (form.pending.value || saved.value) return
  checked.value = true
  refusal.value = null
  dayIncomplete.value = element.value?.querySelector<HTMLInputElement>('[name="occurred_on"]')?.validity?.badInput ?? false
  if (hasInvalid.value || Object.values(problems.value).some(Boolean)) return toFirstError()
  const how = mode.value
  const { ok, value } = await form.run(send)
  // Also after a lost answer, and when somebody left meanwhile: the money may have moved.
  if (ok || sender.isLast.value) recorded.balancesChanged()
  if (!stillHere()) return
  if (!ok && !props.due.can.settle) return emit('closed')
  if (!ok) return toFirstError()
  saved.value = true
  if (how === 'now') lastAccount.remember(draft.account)
  emit('saved', value.due, value.payment, how)
}

/** Somebody looked, and it is not there: record it as something new. */
function saveAsNew(): void {
  sender.renew()
  void save()
}
</script>

<template>
  <form ref="element" class="flex max-w-xl flex-col gap-5" novalidate autocomplete="off" data-testid="payment-form" @submit.prevent="save">
    <div class="rounded-tile bg-surface p-4" data-testid="payment-left">
      <p class="text-body text-muted">{{ t(`dues.pay.left_of.${due.direction}`, { name: isolate(due.contact.name) }) }}</p>
      <p class="text-ink"><UiMoney v-bind="due.remaining" class="wrap-anywhere text-stat" /></p>
      <p v-if="due.waiting.amount" class="text-body text-muted" data-testid="payment-waiting">{{ t('dues.pay.waits', { waiting: inWords(due.waiting), left: inWords(left) }) }}</p>
    </div>

    <div v-if="can('transactions.view')" role="group" :aria-label="t('dues.pay.how')" class="grid grid-cols-[auto_1fr] gap-2 sm:grid-cols-2" data-testid="payment-mode">
      <button
        v-for="way in (['now', 'recorded'] as const)"
        :key="way"
        type="button"
        class="flex min-h-11 items-center justify-center gap-1.5 rounded-field border px-2.5 py-2 text-center text-button"
        :class="mode === way ? 'border-primary bg-primary-soft text-primary-strong' : 'border-muted/70 bg-ground text-ink hover:bg-surface'"
        :aria-pressed="mode === way"
        :disabled="form.pending.value"
        :data-testid="`mode-${way}`"
        @click="mode = way"
      >
        <UiIcon v-if="mode === way" name="check" :size="16" />{{ t(`dues.pay.${way}`) }}
      </button>
    </div>

    <div v-show="mode === 'now'" class="flex flex-col gap-5" data-pane="now">
      <div>
        <MoneyInput
          v-model="draft.amount"
          v-model:invalid="invalid.amount"
          :currency="due.amount.currency"
          :label="t('dues.form.amount')"
          name="amount"
          required
          :error="mode === 'now' ? amountError : undefined"
          class="[&_input]:text-stat [&_input]:font-bold"
        />
        <p role="status" class="mt-1.5 text-body text-ink" data-testid="stays">{{ stays }}</p>
      </div>
      <AccountPicker v-model="draft.account" :label="t(`dues.pay.account.${due.direction}`)" required :error="problem('account') ?? form.fieldError('account_id')" data-field="account" />
      <div v-if="asksPaid">
        <MoneyInput
          :key="accountCurrency!"
          v-model="draft.paid"
          v-model:invalid="invalid.paid"
          :currency="accountCurrency!"
          :label="t(`dues.pay.paid.${due.direction}`)"
          :hint="t('dues.pay.paid_hint', { currency: currencyInText(accountCurrency!, locale) })"
          name="paid"
          required
          :error="problem('paid') ?? ofFields('paid', 'paid.amount', 'paid.currency')"
        />
        <p v-if="cost" role="status" class="mt-1.5 text-body text-muted" data-testid="unit-cost"><ExchangeRateText v-bind="cost" /></p>
        <UiNotice v-if="emptied && draft.paid === null" class="mt-3" data-testid="asks-again">{{ t('transactions.form.currency_changed') }}</UiNotice>
      </div>
      <TransactionRate
        v-if="takesRate"
        :key="accountCurrency!"
        v-model="rate"
        v-model:invalid="invalid.rate"
        :currency="accountCurrency!"
        :base="base"
        :day="draft.day"
        :needed="missingFor === rateKey"
        :checked="checked"
        :error="ofFields('fx_typed', 'fx_typed.rate', 'fx_typed.per')"
      />
      <div class="flex flex-col gap-3">
        <UiField v-slot="{ id: field, describedBy, invalid: isWrong }" :label="t('transactions.form.day')" :error="problem('day') ?? form.fieldError('occurred_on')" required>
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
        <UiNotice v-if="isAhead" data-testid="ahead">{{ t('dues.pay.ahead') }}</UiNotice>
      </div>
      <p v-if="isApart" class="text-body text-muted" data-testid="payment-apart">{{ t(`dues.pay.apart.${due.direction}`) }}</p>
      <CategoryPicker v-else-if="can('categories.view')" v-model="draft.category" :kind="isIncoming ? 'income' : 'expense'" :label="t('dues.pay.category')" :error="form.fieldError('category_id')" />
      <UiInput v-model="draft.note" :label="t('dues.pay.note')" :hint="t('dues.pay.note_hint', { title: isolate(due.title) })" name="description" autocomplete="off" :maxlength="500" :error="form.fieldError('description')" />
    </div>

    <div v-if="can('transactions.view')" v-show="mode === 'recorded'" class="flex flex-col gap-5" data-pane="recorded">
      <DueTransactionPicker v-if="mode === 'recorded' || chosen" v-model="chosen" :due="due" :error="mode === 'recorded' ? choiceError : undefined" />
      <MoneyInput
        v-if="chosen"
        :key="chosen.id"
        v-model="linked"
        v-model:invalid="invalid.linked"
        :currency="due.amount.currency"
        :label="t(asksWorth ? 'dues.link.worth' : 'dues.link.amount')"
        :hint="t(asksWorth ? 'dues.link.worth_hint' : 'dues.link.amount_hint')"
        name="linked_amount"
        :required="asksWorth"
        :error="mode === 'recorded' ? amountError : undefined"
      />
    </div>

    <UiNotice v-if="isPrivate" data-testid="private-payment">{{ t(`dues.pay.private.${due.direction}`) }}</UiNotice>
    <UiNotice v-if="refusal?.code === 'due_over_settled'" kind="attention" data-testid="left-changed">{{ t('dues.pay.left_changed', { left: inWords(refusal.left ?? left) }) }}</UiNotice>

    <TransactionUnsure v-if="sender.unsure.value" :unsure="sender.unsure.value" :pending="form.pending.value" :to="`/app/dues/${due.id}`" words="dues.pay.unsure" @again="saveAsNew" />
    <UiNotice v-if="otherError && !sender.isLast.value" kind="danger" data-testid="form-error">
      {{ otherError }}
      <template v-if="form.errorCode.value === 'contact_is_archived' && can('contacts.view')" #action>
        <NuxtLink :to="localePath(`/app/contacts/${due.contact.id}`)" class="inline-flex min-h-11 items-center rounded-nav px-1 text-button text-primary underline-offset-4 hover:underline" data-testid="to-contact">{{ t('dues.pay.to_contact') }}</NuxtLink>
      </template>
    </UiNotice>

    <div class="flex flex-wrap gap-3">
      <UiButton type="submit" :loading="form.pending.value" data-testid="payment-save">{{ mode === 'now' && isAhead ? t('transactions.form.save_planned') : t('common.save') }}</UiButton>
      <UiButton variant="secondary" :disabled="form.pending.value" data-testid="payment-cancel" @click="$emit('cancel')">{{ t('common.cancel') }}</UiButton>
    </div>
    <UnsavedQuestion :guard="guard" />
  </form>
</template>
