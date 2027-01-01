<script setup lang="ts">
import type { ContactSummary } from '#layers/contacts/app/types/contacts'
import type { ApiData, Money } from '~/types/api'
import type { Loan, LoanDirection, LoanInput } from '../types/people'

// Lends or borrows (POST /loans): the loan, and the money that moved with it. An old loan moves nothing, so it has no
// account. What will happen stands beside it and follows what is typed.
const props = defineProps<{ direction: LoanDirection }>()
const emit = defineEmits<{ saved: [loan: Loan]; cancel: [] }>()

const { t } = useI18n()
const { can } = useCapabilities()
const accounts = useAccounts()
const lastAccount = useLastAccount()
const recorded = useRecorded()
const stillHere = useStillHere()
const form = useFormSubmit()
const sender = useOncePost()
const { money: inWords } = useWorkText()

const canRecord = computed(() => can('transactions.create') && can('accounts.view'))
const money = useMoneyFrom({ account: canRecord.value })
const { from, account } = money

const draft = reactive({ direction: props.direction, contact: null as ContactSummary | null, amount: null as number | null, currency: money.base.value as string | null, due: '', note: '' })
const isOld = ref(!canRecord.value)
const invalidAmount = ref(false)
const checked = ref(false)
const isDueIncomplete = ref(false)
watch(() => draft.due, () => (isDueIncomplete.value = false))

const isLent = computed(() => draft.direction === 'lent')
const currency = computed(() => (isOld.value ? draft.currency : money.currency.value) ?? money.base.value)
const amount = computed<Money | null>(() => (!invalidAmount.value && draft.amount && draft.amount > 0 ? { amount: draft.amount, currency: currency.value } : null))

/** What follows from what is typed so far. */
const happens = computed(() => {
  const way = draft.direction
  const name = isolate(draft.contact?.name)
  const lines = [isOld.value ? t('people.lend.happens.old') : account.value && amount.value ? t(`people.lend.happens.${way}.account`, { account: isolate(account.value.name), amount: inWords(amount.value) }) : null]
  if (amount.value) lines.push(name ? t(`people.lend.happens.${way}.owed`, { name, amount: inWords(amount.value) }) : t(`people.lend.happens.${way}.owed_unnamed`, { amount: inWords(amount.value) }))
  return lines[0] || amount.value ? [...lines.filter(Boolean), t(`people.lend.happens.${way}.apart`)] : [t('people.lend.happens.start'), t(`people.lend.happens.${way}.apart`)]
})

// --- what is wrong ----------------------------------------------------------------------------------------------------
const problems = computed(() => ({
  contact: draft.contact ? null : t('people.form.missing.contact'),
  amount: invalidAmount.value ? t('currency.money.number') : draft.amount === null ? t('transactions.form.missing.amount') : draft.amount <= 0 ? t('transactions.form.missing.zero') : draft.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null,
  account: isOld.value || account.value ? null : t('people.form.missing.account'),
  currency: isOld.value && !draft.currency ? t('dues.form.missing.currency') : null,
  day: isOld.value ? null : money.dayProblem.value,
  due: isDueIncomplete.value || (draft.due && !isDueDay(draft.due)) ? t('dues.form.day_incomplete') : null,
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const shown = /^(contact_id|amount(\..+)?|account_id|occurred_on|due_on|notes|fx_typed(\..+)?)$/
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !shown.test(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('[type="submit"]'))?.focus()
}

// --- saving -------------------------------------------------------------------------------------------------------------
const saved = ref(false)
const isDirty = computed(() => !saved.value && (!!draft.contact || draft.amount !== null || invalidAmount.value || !!draft.due || !!draft.note.trim() || money.isDirty.value || (isOld.value && canRecord.value)))
const guard = useUnsavedGuard(() => isDirty.value)

const input = (): LoanInput => ({
  direction: draft.direction,
  contact_id: draft.contact!.id,
  amount: amount.value!,
  ...(draft.due ? { due_on: draft.due } : {}),
  ...(draft.note.trim() ? { notes: draft.note.trim() } : {}),
  ...(isOld.value ? {} : money.input()),
})

async function save(): Promise<void> {
  if (form.pending.value || saved.value) return
  checked.value = true
  money.readDay(element.value)
  isDueIncomplete.value = element.value?.querySelector<HTMLInputElement>('[name="due_on"]')?.validity?.badInput ?? false
  if ((!isOld.value && money.takesRate.value && money.invalidRate.value) || Object.values(problems.value).some(Boolean)) return toFirstError()
  const rateKey = money.rateKey.value
  const { ok, value } = await form.run(async () => {
    try {
      return (await sender.post<ApiData<Loan>>('/loans', input())).data
    } catch (cause) {
      if (isApiError(cause) && cause.is('exchange_rate_missing')) money.missingFor.value = rateKey
      if (isApiError(cause) && cause.fields.account_id) void accounts.refresh()
      throw cause
    }
  })
  // Also after a lost answer, and when somebody left meanwhile: the money may have moved.
  if (ok || sender.isLast.value) recorded.balancesChanged()
  if (!stillHere()) return
  if (!ok) return toFirstError()
  saved.value = true
  if (!isOld.value) lastAccount.remember(from.account)
  emit('saved', value)
}
/** Somebody looked, and it is not there: record it as something new. */
function saveAsNew(): void {
  sender.renew()
  void save()
}

const dayClasses = 'min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink'
</script>

<template>
  <div class="grid items-start gap-[18px] lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)] lg:gap-[22px]">
    <UiCard as="div">
      <form ref="element" class="flex flex-col gap-5" novalidate autocomplete="off" data-testid="loan-form" @submit.prevent="save">
        <div role="group" :aria-label="t('people.lend.way')" class="flex flex-wrap gap-2">
          <CategoryFilterChip v-for="way in (['lent', 'borrowed'] as const)" :key="way" :label="t(`people.lend.ways.${way}`)" :pressed="draft.direction === way" :disabled="form.pending.value" :data-way="way" @click="draft.direction = way" />
        </div>
        <div class="grid items-start gap-5 sm:grid-cols-2">
          <ContactPicker v-model="draft.contact" :label="t(`people.lend.who.${draft.direction}`)" :flow="isLent ? 'out' : 'in'" required :error="problem('contact', 'contact_id')" />
          <MoneyInput v-model="draft.amount" v-model:invalid="invalidAmount" :currency="currency" :label="t('people.lend.amount')" name="amount" required :error="problem('amount', 'amount', 'amount.amount', 'amount.currency')" />
        </div>
        <div class="grid items-start gap-5 sm:grid-cols-2">
          <div class="flex flex-col gap-1">
            <AccountPicker v-if="!isOld" v-model="from.account" :label="t(`people.lend.account.${draft.direction}`)" required :error="problem('account', 'account_id')" data-field="account" />
            <CurrencyPicker v-else v-model="draft.currency" :label="t('dues.form.currency')" name="currency" required :error="problem('currency')" />
            <UiCheckbox v-if="canRecord" v-model="isOld" :label="t('people.lend.old')" :hint="t('people.lend.old_hint')" name="old" data-testid="old-loan" />
            <p v-else class="mt-1 text-caption text-muted" data-testid="only-old">{{ t('people.lend.only_old') }}</p>
          </div>
          <UiField v-if="!isOld" v-slot="{ id, describedBy, invalid }" :label="t('people.lend.day')" :error="problem('day', 'occurred_on')" required>
            <input :id="id" v-model="from.day" type="date" name="occurred_on" :min="FIRST_ENTRY_DAY" :max="LAST_ENTRY_DAY" required :aria-describedby="describedBy" :aria-invalid="invalid || undefined" :class="[dayClasses, invalid ? 'border-danger' : 'border-muted/70']">
          </UiField>
        </div>
        <TransactionRate
          v-if="!isOld && money.takesRate.value"
          :key="money.currency.value!"
          v-model="from.rate"
          v-model:invalid="money.invalidRate.value"
          :currency="money.currency.value!"
          :base="money.base.value"
          :day="from.day"
          :needed="money.missingFor.value === money.rateKey.value"
          :checked="checked"
          :error="form.fieldError('fx_typed') ?? form.fieldError('fx_typed.rate') ?? form.fieldError('fx_typed.per')"
        />
        <div class="grid items-start gap-5 sm:grid-cols-2">
          <UiField v-slot="{ id, describedBy, invalid }" :label="t('people.lend.due')" :error="problem('due', 'due_on')">
            <input :id="id" v-model="draft.due" type="date" name="due_on" :min="FIRST_DUE_DAY" :max="LAST_DUE_DAY" :aria-describedby="describedBy" :aria-invalid="invalid || undefined" :class="[dayClasses, invalid ? 'border-danger' : 'border-muted/70']">
          </UiField>
          <UiInput v-model="draft.note" :label="t('people.lend.note')" name="notes" autocomplete="off" :maxlength="2000" :error="form.fieldError('notes')" />
        </div>
        <OthersSeeNotice :private="!isOld && account?.visibility === 'private'" />

        <TransactionUnsure v-if="sender.unsure.value" :unsure="sender.unsure.value" :pending="form.pending.value" to="/app/people" words="people.lend.unsure" @again="saveAsNew" />
        <UiNotice v-if="otherError && !sender.isLast.value" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
        <div class="flex flex-wrap gap-3">
          <UiButton type="submit" :loading="form.pending.value" data-testid="loan-save">{{ t('people.lend.save') }}</UiButton>
          <UiButton variant="secondary" :disabled="form.pending.value" data-testid="loan-cancel" @click="$emit('cancel')">{{ t('people.form.not_now') }}</UiButton>
        </div>
      </form>
    </UiCard>
    <UiCard :title="t('people.lend.happens.title')" data-testid="happens">
      <div role="status" class="flex flex-col gap-3 text-body text-ink">
        <p v-for="(line, at) in happens" :key="at">{{ line }}</p>
      </div>
    </UiCard>
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
