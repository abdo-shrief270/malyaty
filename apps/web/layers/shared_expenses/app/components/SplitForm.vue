<script setup lang="ts">
import type { Transaction } from '#layers/transactions/app/types/transactions'
import type { ApiData, Money } from '~/types/api'
import type { SplitPerson } from '../composables/useSplitShares'
import type { SharedExpense, SplitChanges, SplitInput } from '../types/splits'

// Splits a cost: a new one, one that is recorded (`transaction`), or changes who pays what of one that is split (`split`; the
// amount and the account stay then). What each pays is worked out here while it is typed, and the API's answer counts.
const props = withDefaults(defineProps<{ split?: SharedExpense | null; transaction?: Transaction | null; reload?: () => Promise<void> }>(), { split: null, transaction: null, reload: undefined })
const emit = defineEmits<{ saved: [split: SharedExpense]; cancel: [] }>()

const { t, locale } = useI18n()
const { can } = useCapabilities()
const api = useWorkspaceApi()
const accounts = useAccounts()
const lastAccount = useLastAccount()
const recorded = useRecorded()
const stillHere = useStillHere()
const form = useFormSubmit()
const sender = useOncePost()
const { money: inWords } = useWorkText()

/** The expense is there already: how much, from where and when is not asked. */
const isRecorded = !!props.split || !!props.transaction
const money = useMoneyFrom({ account: !isRecorded })
const { from } = money

const startCategory = props.split?.category?.id ?? props.transaction?.lines[0]?.category?.id ?? null
const startTitle = (props.split?.title ?? props.transaction?.description ?? '').slice(0, 150)
const draft = reactive({ title: startTitle, amount: null as number | null, category: startCategory })
const invalidAmount = ref(false)
const checked = ref(false)

const fixed = computed<Money | null>(() => props.split?.total ?? props.transaction?.amount ?? null)
const currency = computed(() => fixed.value?.currency ?? money.currency.value ?? money.base.value)
const total = computed<number | null>(() => fixed.value?.amount ?? (!invalidAmount.value && draft.amount && draft.amount > 0 ? draft.amount : null))
const shares = useSplitShares(() => total.value, props.split)
const inCurrency = (amount: number | null): Money => ({ amount: amount ?? 0, currency: currency.value })

const about = computed(() => {
  const [amount, account, day] = props.split
    ? [props.split.total, props.split.transaction.account.name, props.split.transaction.occurred_on]
    : [props.transaction?.amount, props.transaction?.account.name, props.transaction?.occurred_on]
  return amount ? t('splits.form.recorded', { amount: inWords(amount), account: isolate(account), date: formatDate(day, locale.value) }) : null
})
const isPrivate = computed(() => (props.transaction ?? accounts.find(props.split?.transaction.account.id ?? from.account))?.visibility === 'private')

// --- what is wrong ------------------------------------------------------------------------------------------------------
const problems = computed(() => ({
  title: draft.title.trim() ? null : t('splits.form.missing.title'),
  ...(isRecorded
    ? { amount: null, account: null, day: null }
    : {
        amount: invalidAmount.value ? t('currency.money.number') : draft.amount === null ? t('transactions.form.missing.amount') : draft.amount <= 0 ? t('transactions.form.missing.zero') : draft.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null,
        account: money.account.value ? null : t('people.form.missing.account'),
        day: money.dayProblem.value,
      }),
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
/** Whose part the API refused, because something is paid of it. */
const paidBy = ref<string | null>(null)
function errorOf(person?: SplitPerson): string | null {
  if (!person) return form.fieldError('shares') ?? null
  if (person.contact && person.contact.id === paidBy.value) return form.error.value
  const name = shares.fieldOf(person)
  return ['', '.contact_id', '.amount', '.amount.amount', '.percent'].map((part) => form.fieldError(name + part)).find(Boolean) ?? null
}
const isWrong = computed(() => Object.values(problems.value).some(Boolean) || (!isRecorded && money.takesRate.value && money.invalidRate.value) || (sharesMatter.value && (shares.isOver.value || !shares.others.value.length || shares.others.value.some((one) => shares.problemOf(one)))))
/** Changing only the title does not send the parts again. */
const sharesMatter = computed(() => !props.split || shares.isChanged.value)

const shown = /^(title|amount(\..+)?|account_id|category_id|occurred_on|shares(\.\d+(\.(contact_id|amount|percent)(\..+)?)?)?|fx_typed(\..+)?)$/
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !shown.test(name))
  if (odd) return form.fieldError(odd)
  return names.length || (paidBy.value && shares.has(paidBy.value)) ? null : form.error.value
})

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  const list = shares.others.value.length || form.error.value ? null : element.value?.querySelector<HTMLElement>('[data-testid="add-person"]')
  if (wrong || list || isFocusLost()) (wrong ?? list ?? element.value?.querySelector<HTMLElement>('[type="submit"]'))?.focus()
}

// --- saving ---------------------------------------------------------------------------------------------------------------
const saved = ref(false)
const isDirty = computed(() => !saved.value && (draft.title !== startTitle || draft.category !== startCategory || draft.amount !== null || invalidAmount.value || shares.isChanged.value || (!isRecorded && money.isDirty.value)))
const guard = useUnsavedGuard(() => isDirty.value)
/** A change got no answer, and the split does not say that it was made. */
const isUnsure = ref(false)

const category = () => (draft.category === startCategory ? {} : { category_id: draft.category })
const input = (): SplitInput => ({
  title: draft.title.trim(),
  ...category(),
  split_method: shares.method.value,
  shares: shares.input(currency.value),
  ...(props.transaction ? { transaction_id: props.transaction.id } : { ...money.input(), amount: inCurrency(draft.amount) }),
})
const changes = (): SplitChanges => ({
  ...(draft.title.trim() === props.split!.title ? {} : { title: draft.title.trim() }),
  ...category(),
  ...(shares.isChanged.value ? { split_method: shares.method.value, shares: shares.input(currency.value) } : {}),
})
/** Whether a split says what was asked for. */
function isAsAsked(now: SharedExpense, asked: SplitChanges): boolean {
  if (asked.title !== undefined && asked.title !== now.title) return false
  if (asked.category_id !== undefined && asked.category_id !== (now.category?.id ?? null)) return false
  if (!asked.shares) return true
  const wanted = shares.people.value.filter((one) => one.contact || shares.partOf(one)).map((one) => `${one.contact?.id} ${shares.partOf(one)}`)
  const there = now.shares.filter((share) => share.contact || share.amount.amount).map((share) => `${share.contact?.id} ${share.amount.amount}`)
  return asked.split_method === now.split_method && wanted.sort().join() === there.sort().join()
}

async function change(split: SharedExpense): Promise<SharedExpense> {
  const asked = changes()
  if (!Object.keys(asked).length) return split
  try {
    return (await api.patch<ApiData<SharedExpense>>(`/shared-expenses/${split.id}`, asked)).data
  } catch (cause) {
    if (isAnswerLost(cause) && stillHere()) {
      await props.reload?.()
      await nextTick()
      if (props.split && isAsAsked(props.split, asked)) return props.split
      isUnsure.value = true
    }
    throw cause
  }
}
async function create(): Promise<SharedExpense> {
  const rateKey = money.rateKey.value
  try {
    return (await sender.post<ApiData<SharedExpense>>('/shared-expenses', input())).data
  } catch (cause) {
    if (isApiError(cause) && cause.is('exchange_rate_missing')) money.missingFor.value = rateKey
    if (isApiError(cause) && cause.fields.account_id) void accounts.refresh()
    throw cause
  }
}

async function save(): Promise<void> {
  if (form.pending.value || saved.value) return
  checked.value = true
  paidBy.value = null
  isUnsure.value = false
  form.clear()
  money.readDay(element.value)
  if (isWrong.value) return toFirstError()
  const { split } = props
  const { ok, value } = await form.run(async () => {
    try {
      return await (split ? change(split) : create())
    } catch (cause) {
      if (isApiError(cause) && cause.is('due_has_payments')) paidBy.value = String(cause.details.contact_id ?? '') || null
      throw cause
    }
  })
  // Also after a lost answer, and when somebody left meanwhile: the money may have moved.
  if (!isRecorded && (ok || sender.isLast.value)) recorded.balancesChanged()
  if (!stillHere()) return
  if (!ok) return toFirstError()
  saved.value = true
  if (!isRecorded) lastAccount.remember(from.account)
  emit('saved', value)
}
/** Somebody looked, and it is not there: record it as something new. */
function saveAsNew(): void {
  sender.renew()
  void save()
}

const dayClasses = 'min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink'
const figures = computed(() => [
  { key: 'paid', name: t('splits.paid'), money: inCurrency(total.value) },
  { key: 'own', name: t('splits.own'), money: inCurrency(shares.ownPart.value) },
])
</script>

<template>
  <form ref="element" class="grid items-start gap-[18px] lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)] lg:gap-[22px]" novalidate autocomplete="off" data-testid="split-form" @submit.prevent="save">
    <div class="flex min-w-0 flex-col gap-[18px] lg:gap-[22px]">
      <UiCard as="div">
        <div class="grid grid-cols-2 items-start gap-x-[14px] gap-y-5 sm:grid-cols-6">
          <UiInput v-model="draft.title" class="col-span-2 sm:col-span-4" :label="t('splits.form.title')" name="title" required autocomplete="off" :maxlength="150" :error="problem('title', 'title')" />
          <template v-if="!isRecorded">
            <MoneyInput v-model="draft.amount" v-model:invalid="invalidAmount" class="col-span-2" :currency="currency" :label="t('splits.form.amount')" name="amount" required :error="problem('amount', 'amount', 'amount.amount', 'amount.currency')" />
            <AccountPicker v-model="from.account" class="sm:col-span-2" :label="t('splits.form.from')" required :error="problem('account', 'account_id')" data-field="account" />
          </template>
          <CategoryPicker v-if="can('categories.view')" v-model="draft.category" class="sm:col-span-2" :class="{ 'max-sm:col-span-2': isRecorded }" kind="expense" :label="t('splits.form.category')" :error="form.fieldError('category_id')" />
          <UiField v-if="!isRecorded" v-slot="{ id, describedBy, invalid }" class="col-span-2" :label="t('people.lend.day')" :error="problem('day', 'occurred_on')" required>
            <input :id="id" v-model="from.day" type="date" name="occurred_on" :min="FIRST_ENTRY_DAY" :max="LAST_ENTRY_DAY" required :aria-describedby="describedBy" :aria-invalid="invalid || undefined" :class="[dayClasses, invalid ? 'border-danger' : 'border-muted/70']">
          </UiField>
          <p v-if="about" class="col-span-full text-body text-muted" data-testid="recorded">{{ about }}</p>
          <TransactionRate
            v-if="!isRecorded && money.takesRate.value"
            :key="money.currency.value!"
            v-model="from.rate"
            v-model:invalid="money.invalidRate.value"
            class="col-span-full"
            :currency="money.currency.value!"
            :base="money.base.value"
            :day="from.day"
            :needed="money.missingFor.value === money.rateKey.value"
            :checked="checked"
            :error="form.fieldError('fx_typed') ?? form.fieldError('fx_typed.rate') ?? form.fieldError('fx_typed.per')"
          />
        </div>
        <OthersSeeNotice class="mt-4" :private="isPrivate" />
      </UiCard>
      <UiCard :title="t('splits.form.people')">
        <SplitPeople :shares="shares" :currency="currency" :checked="checked && sharesMatter" :disabled="form.pending.value" :error-of="errorOf" />
      </UiCard>
    </div>

    <UiCard as="div" data-testid="split-summary">
      <dl class="flex flex-col divide-y divide-line">
        <div v-for="figure in figures" :key="figure.key" class="flex flex-wrap items-baseline justify-between gap-x-4 py-2.5 first:pt-0" :data-figure="figure.key">
          <dt class="text-body text-muted">{{ figure.name }}</dt>
          <dd class="text-amount text-ink"><UiMoney v-bind="figure.money" class="wrap-anywhere" /></dd>
        </div>
        <div class="flex flex-wrap items-baseline justify-between gap-x-4 py-2.5" data-figure="back">
          <dt class="text-row text-ink">{{ t('splits.back') }}</dt>
          <dd class="text-stat text-ink"><UiMoney v-bind="inCurrency(shares.othersPart.value)" class="wrap-anywhere" /></dd>
        </div>
      </dl>
      <div class="mt-3 flex flex-col gap-3">
        <TransactionUnsure v-if="sender.unsure.value" :unsure="sender.unsure.value" :pending="form.pending.value" to="/app/shared-expenses" words="splits.unsure" @again="saveAsNew" />
        <UiNotice v-if="isUnsure" kind="attention" data-testid="split-unsure">{{ t('splits.unsure.change') }}</UiNotice>
        <UiNotice v-else-if="otherError && !sender.isLast.value" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
        <UiButton type="submit" block :loading="form.pending.value" data-testid="split-save">{{ split ? t('common.save') : total ? t('splits.form.save_amount', { amount: inWords(inCurrency(total)) }) : t('splits.form.save') }}</UiButton>
        <UiButton v-if="split" variant="secondary" block :disabled="form.pending.value" data-testid="split-cancel" @click="$emit('cancel')">{{ t('common.cancel') }}</UiButton>
      </div>
    </UiCard>
    <UnsavedQuestion :guard="guard" />
  </form>
</template>
