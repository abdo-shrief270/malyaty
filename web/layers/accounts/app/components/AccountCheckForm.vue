<script setup lang="ts">
import type { TypedRate } from '#layers/transactions/app/types/transactions'
import type { ApiData } from '~/types/api'
import type { Account, AccountBalanceOnDay, AccountMoney, Reconciliation, ReconciliationInput } from '../types/accounts'

// Compares what the app has in an account on a day with what is really in it, says the difference before anything is
// saved, and records it. What was compared with goes along: when it is another one by now the API refuses, the new
// difference is shown, and the person saves again.
const props = defineProps<{ account: Account }>()
const emit = defineEmits<{ saved: [check: Reconciliation]; cancel: [] }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can, capabilities } = useCapabilities()
const { current: workspace } = useWorkspaces()
const accounts = useAccounts()
const recorded = useRecorded()
const stillHere = useStillHere()
const form = useFormSubmit()
// The compared balance goes along, so a second one with a new key finds another balance and is refused.
const sender = useOncePost({ statusSaysIt: true })
const id = useId()

const path = `/accounts/${props.account.id}`
const { currency, type } = props.account
const isCard = type === 'credit_card'
const base = computed(() => workspace.value?.base_currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')

// --- the day, and what the app has on it ------------------------------------------------------------------------------
/** Empty until the API has said which day it is in the workspace. */
const day = ref('')
const today = ref('')
const dayIncomplete = ref(false)
const app = shallowRef<AccountBalanceOnDay | null>(null)
const balance = useLoad(async () => (await api.get<ApiData<AccountBalanceOnDay>>(`${path}/balance`, { query: { on: day.value || null } })).data)
watch(balance.data, (now) => {
  if (!now) return
  app.value = now
  if (!day.value) day.value = today.value = now.on
})
/** For the day on screen, and not of the one before it. */
const shown = computed(() => (app.value?.on === day.value && !balance.pending.value ? app.value : null))

const checked = ref(false)
const outOfRange = computed(() => {
  if (!isEntryDay(day.value)) return null
  if (day.value > today.value) return t('accounts.check.day_ahead')
  return day.value < props.account.opening_on ? t('accounts.check.day_early', { date: formatDate(props.account.opening_on, locale.value) }) : null
})
const refusedDay = computed(() => (isApiError(balance.error.value) ? balance.error.value.fields.on?.[0] : undefined))
const dayProblem = computed(() => {
  if (dayIncomplete.value || (checked.value && !isEntryDay(day.value))) return t('accounts.check.day_missing')
  return outOfRange.value ?? refusedDay.value ?? form.fieldError('statement_on')
})

const changed = ref(false)
watch(day, (now, before) => {
  dayIncomplete.value = false
  if (!before || !isEntryDay(now) || outOfRange.value) return
  changed.value = false
  form.clear()
  void balance.reload()
})

// --- the real balance ---------------------------------------------------------------------------------------------------
const amount = ref<number | null>(null)
const amountInvalid = ref(false)
/** Of a credit card on which more was paid than was owed. */
const bankOwes = ref(false)
const real = computed(() => {
  if (amount.value === null || amountInvalid.value) return null
  return isCard && !bankOwes.value && amount.value ? -amount.value : amount.value
})
const found = computed(() => (real.value !== null && shown.value ? compareBalances(type, real.value, shown.value.balance.amount) : null))
const isTooFar = computed(() => !!found.value && found.value.size > BigInt(MAX_ENTRY_AMOUNT))
const kind = computed(() => (isTooFar.value ? null : (found.value?.goes ?? null)))
const size = computed<AccountMoney | null>(() => (kind.value ? { amount: Number(found.value!.size), currency } : null))

const amountProblem = computed(() => {
  if (isTooFar.value) return t('accounts.check.too_far')
  if (amount.value === null && !amountInvalid.value && checked.value) return t('accounts.check.missing')
  return form.fieldError('statement_balance') ?? form.fieldError('statement_balance.amount') ?? form.fieldError('statement_balance.currency')
})
const amountLabel = computed(() => t(!isCard ? 'accounts.check.real' : bankOwes.value ? 'accounts.check.real_ahead' : 'accounts.check.real_owed'))

// --- what is needed less often --------------------------------------------------------------------------------------------
const moreOpen = ref(false)
/** One for each kind: the difference turns around while an amount is typed, and what was chosen is there again. */
const category = reactive<Record<'income' | 'expense', string | null>>({ income: null, expense: null })
const note = ref('')
watch(
  () => form.fieldError('category_id') ?? form.fieldError('note'),
  (problem) => problem && (moreOpen.value = true),
)

/** The API has no rate for this day. */
const missingFor = ref('')
const rate = ref<TypedRate | null>(null)
const rateInvalid = ref(false)
const needsRate = computed(() => !!missingFor.value && missingFor.value === day.value && !!kind.value)

// --- an earlier correction that waits -------------------------------------------------------------------------------------
/** The API named only the transaction, and the rest did not load. */
const refusedFor = ref<string | null>(null)
const waiting = computed(() => app.value?.waiting_adjustment ?? null)
const waitsFor = computed(() => waiting.value?.transaction_id ?? refusedFor.value)
async function lookAgain(): Promise<void> {
  refusedFor.value = null
  await balance.reload()
  await toFirstError()
}

// --- saving ---------------------------------------------------------------------------------------------------------------
const saved = ref(false)
const isDirty = computed(() => !saved.value && !waitsFor.value && (amount.value !== null || amountInvalid.value || !!note.value.trim() || !!category.income || !!category.expense))
const guard = useUnsavedGuard(() => isDirty.value)

const root = useTemplateRef<HTMLElement>('root')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = root.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  // The button was off while it was sent, or is gone, and lost the focus.
  if (wrong || isFocusLost()) (wrong ?? root.value?.querySelector<HTMLElement>('[type="submit"], button, a'))?.focus()
}
// The amount is what somebody came for; it is there once the balance is.
watch(
  () => !!app.value && !waitsFor.value,
  async (isThere, was) => {
    if (!isThere || was) return
    await nextTick()
    if (isFocusLost() || document.activeElement?.contains(root.value)) root.value?.querySelector<HTMLInputElement>('[name="statement_balance"]')?.focus({ preventScroll: true })
  },
)

/** An error about anything else shows on its own. */
const ownFields = /^(statement_on|statement_balance(\..+)?|note|category_id|fx_typed(\..+)?)$/
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !ownFields.test(name))
  if (odd) return form.fieldError(odd)
  return names.length ? null : form.error.value
})

function input(from: AccountBalanceOnDay, statement: number): ReconciliationInput {
  const chosen = kind.value && category[kind.value]
  return {
    statement_balance: { amount: statement, currency },
    app_balance: from.balance,
    statement_on: day.value,
    ...(note.value.trim() ? { note: note.value.trim() } : {}),
    ...(chosen ? { category_id: chosen } : {}),
    ...(needsRate.value && rate.value ? { fx_typed: rate.value } : {}),
  }
}

async function react(cause: unknown): Promise<void> {
  if (!isApiError(cause)) return
  if (cause.is('exchange_rate_missing')) missingFor.value = day.value
  else if (cause.is('balance_changed')) {
    const now = cause.details.app_balance as AccountMoney | undefined
    form.clear()
    if (now && app.value) app.value = { ...app.value, balance: now }
    else await balance.reload()
    changed.value = true
    void accounts.balancesChanged()
  } else if (cause.is('adjustment_pending')) {
    refusedFor.value = String(cause.details.transaction_id ?? '') || null
    form.clear()
    await balance.reload()
    // Decided in between: the form is there again.
    if (!balance.error.value) refusedFor.value = null
  } else if (isBehind(cause)) void accounts.refresh()
}

async function save(): Promise<void> {
  if (form.pending.value || saved.value) return
  checked.value = true
  dayIncomplete.value = root.value?.querySelector<HTMLInputElement>('[name="statement_on"]')?.validity?.badInput ?? false
  const from = shown.value
  if (!from || real.value === null || isTooFar.value || dayProblem.value || (needsRate.value && rateInvalid.value)) return toFirstError()
  changed.value = false
  const body = input(from, real.value)
  let failure: unknown = null
  const { ok, value } = await form.run(async () => {
    try {
      return (await sender.post<ApiData<Reconciliation>>(`${path}/reconcile`, body)).data
    } catch (cause) {
      failure = cause
      throw cause
    }
  })
  // Also after a lost answer, and when somebody left meanwhile: it may be recorded.
  if (ok || sender.isLast.value) recorded.balancesChanged()
  if (!stillHere()) return
  if (!ok) {
    await react(failure)
    return toFirstError()
  }
  saved.value = true
  emit('saved', value)
}
const inWords = (money: AccountMoney): string => isolate(formatMoney(Math.abs(money.amount), money.currency, locale.value))
</script>

<template>
  <div ref="root" class="max-w-xl">
    <UiSkeleton v-if="!app && balance.pending.value" shape="form" :count="3" />
    <UiErrorState v-else-if="!app" :error="balance.error.value" @retry="lookAgain" />

    <UiNotice v-else-if="waitsFor" kind="attention" :title="t('accounts.check.waiting.title')" data-testid="check-waiting">
      <p>{{ waiting ? t('accounts.check.waiting.text', { date: formatDate(waiting.statement_on, locale), amount: inWords(waiting.difference) }) : t('accounts.check.waiting.short') }}</p>
      <template #action>
        <UiButton v-if="can('transactions.view')" size="sm" :to="localePath(`/app/transactions/${waitsFor}`)" data-testid="waiting-correction">{{ t('accounts.check.waiting.see') }}</UiButton>
        <UiButton variant="secondary" size="sm" :loading="balance.pending.value" data-testid="look-again" @click="lookAgain">{{ t('accounts.check.waiting.again') }}</UiButton>
      </template>
    </UiNotice>

    <form v-else class="flex flex-col gap-5" novalidate autocomplete="off" data-testid="check-form" @submit.prevent="save">
      <UiField v-slot="{ id: field, describedBy, invalid }" :label="t('accounts.check.day')" :hint="t('accounts.check.day_hint')" :error="dayProblem" required>
        <input
          :id="field"
          v-model="day"
          type="date"
          name="statement_on"
          :min="account.opening_on"
          :max="today"
          required
          :aria-describedby="describedBy"
          :aria-invalid="invalid || undefined"
          class="min-h-12 w-full rounded-button border bg-ground px-4 text-body text-ink"
          :class="invalid ? 'border-danger' : 'border-muted/70'"
        >
      </UiField>

      <div class="rounded-tile bg-surface p-4" aria-live="polite">
        <div class="flex min-h-11 flex-wrap items-center justify-between gap-x-4" data-testid="app-balance">
          <p class="text-body text-muted">{{ t('accounts.check.app') }}</p>
          <AccountBalance v-if="shown" :type="type" :balance="shown.balance" class="text-ink" />
          <span v-else-if="balance.pending.value" class="text-body text-muted">{{ t('states.loading') }}</span>
        </div>
        <UiErrorState v-if="balance.error.value && !refusedDay && !balance.pending.value" :error="balance.error.value" @retry="lookAgain" />
      </div>

      <div>
        <MoneyInput
          v-model="amount"
          v-model:invalid="amountInvalid"
          :currency="currency"
          :negative="!isCard"
          :label="amountLabel"
          :hint="type === 'bank' ? t('accounts.check.real_hint') : undefined"
          name="statement_balance"
          required
          :error="amountProblem"
          class="[&_input]:text-stat [&_input]:font-bold"
        />
        <UiCheckbox v-if="isCard" v-model="bankOwes" :label="t('accounts.check.bank_owes')" name="bank_owes" class="mt-1" />
      </div>

      <UiNotice v-if="changed" kind="attention" data-testid="balance-changed">{{ t('accounts.check.changed') }}</UiNotice>
      <div role="status" data-testid="difference" :data-words="isTooFar ? undefined : found?.words">
        <div v-if="found && !isTooFar" class="rounded-tile bg-surface p-4">
          <template v-if="size">
            <p class="text-body text-muted">{{ t('accounts.check.difference') }}</p>
            <p class="text-body font-semibold wrap-anywhere text-ink">{{ t(`accounts.check.${found.words}`, { amount: inWords(size) }) }}</p>
            <p class="text-body text-ink">{{ t(`accounts.check.goes_${kind}`) }}</p>
          </template>
          <template v-else>
            <p class="flex items-center gap-2 text-body font-semibold text-positive"><UiIcon name="circle-check" :size="20" />{{ t('accounts.check.same') }}</p>
            <p class="text-body text-ink">{{ t('accounts.check.same_text') }}</p>
          </template>
        </div>
      </div>

      <TransactionRate
        v-if="needsRate"
        :key="day"
        v-model="rate"
        v-model:invalid="rateInvalid"
        :currency="currency"
        :base="base"
        :day="day"
        needed
        :checked="checked"
        :error="form.fieldError('fx_typed') ?? form.fieldError('fx_typed.rate') ?? form.fieldError('fx_typed.per')"
      />

      <div>
        <UiButton variant="link" :aria-expanded="moreOpen" :aria-controls="`${id}-more`" data-testid="more-fields" @click="moreOpen = !moreOpen">
          {{ t('accounts.check.more_fields') }}
          <UiIcon name="chevron-down" :size="20" :class="{ 'rotate-180': moreOpen }" />
        </UiButton>
        <div v-show="moreOpen" :id="`${id}-more`" class="mt-3 flex flex-col gap-5" data-testid="more">
          <template v-if="can('categories.view')">
            <CategoryPicker v-if="kind" :key="kind" v-model="category[kind]" :kind="kind" :label="t('accounts.check.category')" :error="form.fieldError('category_id')" />
            <p v-else class="text-body text-muted" data-testid="no-category">{{ t('accounts.check.category_later') }}</p>
          </template>
          <UiInput v-model="note" :label="t('accounts.check.note')" name="note" :maxlength="500" autocomplete="off" :error="form.fieldError('note')" />
        </div>
      </div>

      <TransactionUnsure v-if="sender.unsure.value && sender.isLast.value" :unsure="sender.unsure.value" :pending="form.pending.value" :to="`/app/accounts/${account.id}`" words="accounts.check.unsure" />
      <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>

      <div class="flex flex-wrap gap-3">
        <UiButton type="submit" :loading="form.pending.value" data-testid="check-save">{{ t('common.save') }}</UiButton>
        <UiButton variant="secondary" :disabled="form.pending.value" data-testid="check-cancel" @click="$emit('cancel')">{{ t('common.cancel') }}</UiButton>
      </div>
    </form>
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
