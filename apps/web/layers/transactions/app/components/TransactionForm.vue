<script setup lang="ts">
import type { AttachmentUploads } from '#layers/attachments/app/composables/useAttachmentUploads'
import type { ApiData } from '~/types/api'
import type { EntryInput, Transaction, TransactionStatus, TransactionTemplate, TransactionType, TypedRate } from '../types/transactions'
import type { EntryDraft } from '../utils/entry-draft'

// Records an expense, an income or a transfer, or changes one (`transaction`). A change sends only what is different.
//
//   start         what a new one begins with
//   template      records what this template says, with what is changed here; `start` has its fields
//   uploads       files for a new one; the page sends them after `saved`
//   reload        gets the newest version into `transaction`: asked for when a change got no answer or was refused
const props = withDefaults(defineProps<{ transaction?: Transaction | null; start?: EntryDraft; template?: TransactionTemplate | null; uploads?: AttachmentUploads; reload?: () => Promise<void> }>(), {
  transaction: null,
  start: undefined,
  template: null,
  uploads: undefined,
  reload: undefined,
})
const emit = defineEmits<{ saved: [transaction: Transaction, asked: TransactionStatus]; cancel: [] }>()

const { t, locale } = useI18n()
const api = useWorkspaceApi()
const { today } = useExchangeRates()
const accounts = useAccounts()
const lastAccount = useLastAccount()
const recorded = useRecorded()
const stillHere = useStillHere()
const form = useFormSubmit()
const sender = useOncePost()

const begin = props.transaction ? draftOf(props.transaction) : (props.start ?? emptyDraft('expense'))
const draft = reactive<EntryDraft>(copyDraft(begin))
/** What the form was filled with, to tell what is different. */
let filled = copyDraft(begin)

const known = computed(() => {
  const { transaction } = props
  if (!transaction) return currenciesOf(props.template?.payload)
  const { from, to } = transferSides(transaction)
  return Object.fromEntries([from, to].flatMap(({ account, amount }) => (account && amount ? [[account.id, amount.currency]] : [])))
})
const entry = useEntryDraft(draft, { known: () => known.value })

// The account somebody recorded in last, as soon as there is a list to choose from. Not over a choice made meanwhile. The
// amount of a template says in which currency it has to be: without an account in that one the choice stays open.
const isForeignTemplate = computed(() => !!draft.currency && !draft.account && accounts.list.value !== null && !accounts.active.value.some((account) => account.id !== draft.to && account.currency === draft.currency))
watch(
  () => accounts.active.value.length > 0,
  (isThere) => {
    if (!isThere || props.transaction || draft.account) return
    draft.account = filled.account = lastAccount.first({ currency: draft.currency, except: draft.to })
  },
  { immediate: true },
)
onMounted(() => void accounts.load())

// --- the day, the rate and the status ---------------------------------------------------------------------------------
const day = ref(props.transaction?.occurred_on ?? today.value)
let filledDay = day.value
const dayIncomplete = ref(false)
watch(day, () => (dayIncomplete.value = false))
// Which day it is in the workspace is the API's to say, and it can take a moment.
watch(today, (now) => {
  if (!props.transaction && day.value === filledDay) day.value = filledDay = now
})
const isAhead = computed(() => isEntryDay(day.value) && day.value > today.value)

const rate = ref<TypedRate | null>(props.transaction?.fx_typed ?? null)
let filledRate = rate.value
const rateInvalid = ref(false)
const rateFields = ref(0)
/** The API has no rate for this currency and day. */
const missingFor = ref('')
const rateKey = computed(() => `${entry.currency.value} ${day.value}`)
/** The rate of the record stays while its currency and its day do. */
const savedRate = computed(() => (props.transaction && !props.transaction.fx_typed && entry.currency.value === transferSides(props.transaction).from.amount?.currency && day.value === props.transaction.occurred_on ? props.transaction.fx_rate : null))
watch(
  () => entry.currency.value,
  () => (rate.value = null),
)

const wanted = ref<Exclude<TransactionStatus, 'void'>>('posted')
/** A day to come cannot be recorded as done. */
const status = computed(() => (wanted.value === 'posted' && isAhead.value ? 'pending' : wanted.value))

// --- a newer version of the record -------------------------------------------------------------------------------------
watch(
  () => props.transaction,
  (transaction) => {
    if (!transaction) return
    // What was not touched here follows, so that saving does not put back what somebody else changed.
    const now = draftOf(transaction)
    for (const name of Object.keys(now) as (keyof EntryDraft)[]) if (sameDraft(draft[name], filled[name])) Object.assign(draft, { [name]: copyDraft(now[name]) })
    filled = now
    if (day.value === filledDay) day.value = transaction.occurred_on
    filledDay = transaction.occurred_on
    if (sameDraft(rate.value, filledRate)) {
      rate.value = transaction.fx_typed
      rateFields.value += 1
    }
    filledRate = transaction.fx_typed
  },
)

const saved = ref(false)
const isDirty = computed(() => !saved.value && (!sameDraft(draft, filled) || day.value !== filledDay || !sameDraft(rate.value, filledRate) || rateInvalid.value || !!props.uploads?.drafts.value.length))
const guard = useUnsavedGuard(() => isDirty.value)

// --- what is wrong ----------------------------------------------------------------------------------------------------
const checked = ref(false)
const dayProblem = computed(() => {
  if (dayIncomplete.value || !isEntryDay(day.value)) return checked.value ? t('transactions.form.missing.day') : null
  // It counts in the balance already, which a day to come cannot.
  return props.transaction?.status === 'posted' && isAhead.value ? t('transactions.form.ahead_recorded') : null
})
const ofField: Record<string, EntryField> = { account_id: 'account', from_account_id: 'account', to_account_id: 'to', amount: 'amount', received: 'received', lines: 'lines' }
function problemOf(...names: string[]): string | undefined {
  const own = names.map((name) => ofField[name]).find((field) => field && entry.problems.value[field])
  if (own && checked.value) return entry.problems.value[own]
  return names.map((name) => form.fieldError(name)).find(Boolean)
}
/** Fields the API can name; an error about any other shows on its own. */
const shown = /^(type|account_id|from_account_id|to_account_id|amount(\..+)?|received(\..+)?|occurred_on|description|contact_id|branch_id|tag_ids(\..+)?|lines(\.\d+\.(category_id|amount(\.amount)?|note|project_id|cost_center_id|department_id))?|fx_typed(\..+)?|status)$/
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !shown.test(name))
  if (odd) return form.fieldError(odd)
  return names.length ? null : form.error.value
})

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  // The button was off while it was sent, and lost the focus.
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('[type="submit"]'))?.focus()
}

// --- saving -----------------------------------------------------------------------------------------------------------
const typedRate = computed(() => (entry.takesRate.value ? rate.value : null))

function changesOf(transaction: Transaction): Partial<EntryInput> {
  const was = draftOf(transaction)
  const { from, to } = transferSides(transaction)
  const changes = entryChanges(entry.input(), entryInput(was, from.amount?.currency ?? transaction.amount.currency, to.amount?.currency ?? null))
  if (day.value !== transaction.occurred_on) changes.occurred_on = day.value
  if (entry.takesRate.value && !sameDraft(typedRate.value, transaction.fx_typed)) changes.fx_typed = typedRate.value
  return changes
}

/** `change`: a change that got no answer; sending it again does no harm. */
const isUnsaved = ref(false)
async function change(transaction: Transaction): Promise<Transaction> {
  const changes = changesOf(transaction)
  if (!Object.keys(changes).length) return transaction
  try {
    return (await api.patch<ApiData<Transaction>>(`/transactions/${transaction.id}`, changes)).data
  } catch (cause) {
    if (isBehind(cause) && stillHere()) {
      await props.reload?.()
      await nextTick()
      // It was saved after all.
      if (isAnswerLost(cause) && props.transaction && !Object.keys(changesOf(props.transaction)).length) return props.transaction
    }
    isUnsaved.value = isAnswerLost(cause)
    throw cause
  }
}

async function create(): Promise<Transaction> {
  const { type, ...fields } = entry.input()
  const body = { ...fields, occurred_on: day.value, status: status.value, ...(typedRate.value ? { fx_typed: typedRate.value } : {}) }
  if (props.template) return (await sender.post<ApiData<Transaction>>(`/templates/${props.template.id}/use`, withoutUntouched(body, props.template.payload))).data
  return (await (type ? sender.post<ApiData<Transaction>>('/transactions', { type, ...body }) : sender.post<ApiData<Transaction>>('/transactions/transfer', body))).data
}

async function save(): Promise<void> {
  if (form.pending.value || saved.value) return
  checked.value = true
  isUnsaved.value = false
  dayIncomplete.value = element.value?.querySelector<HTMLInputElement>('[name="occurred_on"]')?.validity?.badInput ?? false
  if (!entry.isReady.value || dayProblem.value || (entry.takesRate.value && rateInvalid.value)) return toFirstError()
  const { transaction } = props
  const asked = transaction?.status ?? status.value
  const key = rateKey.value
  const { ok, value } = await form.run(() => (transaction ? change(transaction) : create()))
  // Also after a lost answer, and when somebody left meanwhile: the money may have moved.
  if (ok || sender.isLast.value || isUnsaved.value) recorded.balancesChanged()
  if (!stillHere()) return
  if (!ok) {
    if (form.errorCode.value === 'exchange_rate_missing') missingFor.value = key
    return toFirstError()
  }
  saved.value = true
  if (!transaction) lastAccount.remember(draft.account)
  emit('saved', value, asked)
}

/** Somebody looked, and it is not in the list: record it as something new. */
function saveAsNew(): void {
  sender.renew()
  void save()
}

const types = computed<readonly TransactionType[]>(() => {
  if (props.template) return [props.template.payload.type]
  if (!props.transaction) return transactionTypes
  return props.transaction.type === 'transfer' ? ['transfer'] : ['expense', 'income']
})
const saveLabel = computed(() => {
  if (props.transaction) return t('common.save')
  if (status.value === 'draft') return t('transactions.form.save_draft')
  return t(status.value === 'pending' ? (isAhead.value ? 'transactions.form.save_planned' : 'transactions.form.save_waiting') : 'common.save')
})
const statuses = computed(() => (['posted', 'pending', 'draft'] as const).map((value) => ({ value, label: t(`transactions.form.status.${value}`), disabled: value === 'posted' && isAhead.value })))
</script>

<template>
  <!-- On a phone the bar with the buttons stays at the bottom: whatever gets the focus stops above it. -->
  <form ref="element" class="flex max-w-xl flex-col gap-5 max-lg:[&_:is(input,select,textarea,button,a)]:scroll-mb-28" novalidate autocomplete="off" data-testid="transaction-form" @submit.prevent="save">
    <TransactionFields v-model:draft="draft" :entry="entry" :types="types" :problem-of="problemOf" :is-new="!transaction" :more-open="!!uploads?.drafts.value.length" :focus-amount="!transaction">
      <template #after-accounts>
        <UiNotice v-if="isForeignTemplate" data-testid="other-currency">{{ t('transactions.templates.other_currency', { currency: currencyInText(draft.currency!, locale) }) }}</UiNotice>
        <TransactionRate
          v-if="entry.takesRate.value"
          :key="`${entry.currency.value} ${rateFields}`"
          v-model="rate"
          v-model:invalid="rateInvalid"
          :currency="entry.currency.value"
          :base="entry.base.value"
          :day="day"
          :saved="savedRate"
          :needed="missingFor === rateKey"
          :checked="checked"
          :error="form.fieldError('fx_typed') ?? form.fieldError('fx_typed.rate') ?? form.fieldError('fx_typed.per')"
        />
      </template>
      <template #after-category>
        <div class="flex flex-col gap-3">
          <UiField v-slot="{ id: field, describedBy, invalid }" :label="t('transactions.form.day')" :error="dayProblem ?? form.fieldError('occurred_on')" required>
            <input
              :id="field"
              v-model="day"
              type="date"
              name="occurred_on"
              :min="FIRST_ENTRY_DAY"
              :max="LAST_ENTRY_DAY"
              required
              :aria-describedby="describedBy"
              :aria-invalid="invalid || undefined"
              class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink"
              :class="invalid ? 'border-danger' : 'border-muted/70'"
            >
          </UiField>
          <UiNotice v-if="isAhead && !transaction" data-testid="ahead">{{ t(wanted === 'draft' ? 'transactions.form.ahead_draft' : 'transactions.form.ahead') }}</UiNotice>
        </div>
      </template>
      <template v-if="!transaction" #more>
        <div v-if="uploads" class="flex flex-col gap-1.5">
          <h2 class="text-body font-semibold text-ink">{{ t('transactions.form.files') }}</h2>
          <AttachmentPicker :uploads="uploads" />
        </div>
        <UiSelect :model-value="status" :label="t('transactions.form.status.label')" :options="statuses" :hint="t(`transactions.form.status.${status}_hint`)" name="status" :error="form.fieldError('status')" @update:model-value="(value: string) => (wanted = value as typeof wanted)" />
      </template>
    </TransactionFields>

    <TransactionUnsure v-if="sender.unsure.value" :unsure="sender.unsure.value" :pending="form.pending.value" @again="saveAsNew" />
    <UiNotice v-if="isUnsaved" kind="attention" data-testid="unsaved-change">{{ t('transactions.unsure.change') }}</UiNotice>
    <UiNotice v-else-if="otherError && !sender.isLast.value" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>

    <div class="sticky bottom-0 z-10 -mx-1 flex flex-wrap gap-3 border-t border-line bg-ground px-1 py-3 lg:static lg:mx-0 lg:border-0 lg:p-0" data-testid="transaction-bar">
      <UiButton type="submit" class="flex-1 sm:flex-none" :loading="form.pending.value" data-testid="transaction-save">{{ saveLabel }}</UiButton>
      <UiButton variant="secondary" :disabled="form.pending.value" data-testid="transaction-cancel" @click="$emit('cancel')">{{ t('common.cancel') }}</UiButton>
    </div>
    <UnsavedQuestion :guard="guard" />
  </form>
</template>
