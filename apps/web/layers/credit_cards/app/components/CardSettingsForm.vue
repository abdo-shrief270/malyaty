<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Card, CardSettingsInput } from '../types/cards'
import type { CardPercentField, CardSettingsFields } from '../utils/card-settings'

// What the bank agreed on for a card. The API replaces all of it, so all of it is sent.
//
//   reload   gets the newest version into `card`: asked for when a change got no answer or was refused
const props = defineProps<{ card: Card; reload: () => Promise<void>; cancels?: boolean }>()
const emit = defineEmits<{ saved: [card: Card]; cancel: [] }>()

const { t, locale } = useI18n()
const api = useWorkspaceApi()
const form = useFormSubmit()
const stillHere = useStillHere()

const draft = reactive<CardSettingsFields>(cardFieldsOf(props.card.settings))
let filled = cardFieldsOf(props.card.settings)
watch(
  () => props.card.settings,
  (settings) => {
    const now = cardFieldsOf(settings)
    followRecord(draft, filled, now)
    filled = now
  },
)
const currency = computed(() => props.card.account.currency)
const invalid = reactive({ limit: false, annualFee: false, lateFee: false })
const checked = ref(false)

const months = computed(() => Array.from({ length: 12 }, (_, at) => ({ value: String(at + 1), label: new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'long', calendar: 'gregory', timeZone: 'UTC' }).format(new Date(Date.UTC(2026, at, 1))) })))
const rewards = computed(() => (['none', 'cashback', 'points'] as const).map((value) => ({ value, label: t(`cards.settings.rewards.${value}`) })))

const ofMoney = (amount: number | null, isInvalid: boolean): string | null => (isInvalid ? t('currency.money.number') : amount !== null && amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null)
const ofPercent = (field: CardPercentField): string | null => (readCardPercent(draft[field], field) === null ? t(`cards.settings.missing.${field === 'least' ? 'least' : 'percent'}`, { count: cardPercents[field].decimals }) : null)
const problems = computed(() => ({
  limit: ofMoney(draft.limit, invalid.limit) ?? (draft.limit === null ? t('transactions.form.missing.amount') : draft.limit <= 0 ? t('transactions.form.missing.zero') : null),
  statementDay: readCardDay(draft.statementDay) ? null : t('cards.settings.missing.day'),
  dueDay: readCardDay(draft.dueDay) ? null : t('cards.settings.missing.day'),
  least: ofPercent('least'),
  interest: ofPercent('interest'),
  annualFee: ofMoney(draft.annualFee, invalid.annualFee),
  annualMonth: draft.annualFee && !draft.annualMonth ? t('cards.settings.missing.month') : null,
  lateFee: ofMoney(draft.lateFee, invalid.lateFee),
  cashFee: ofPercent('cashFee'),
  rewardRate: draft.reward === 'none' ? null : ofPercent('rewardRate'),
}))
type Field = keyof typeof problems.value
/** The name of each field in the API. */
const names: Record<Field, string> = { limit: 'limit', statementDay: 'statement_day', dueDay: 'due_day', least: 'min_payment_percent', interest: 'monthly_interest_rate', annualFee: 'annual_fee', annualMonth: 'annual_fee_month', lateFee: 'late_fee', cashFee: 'cash_advance_fee_percent', rewardRate: 'reward_rate' }
const problem = (field: Field): string | undefined => (checked.value ? problems.value[field] : null) ?? [names[field], `${names[field]}.amount`, `${names[field]}.currency`].map((name) => form.fieldError(name)).find(Boolean)
const otherError = computed(() => {
  const refused = Object.keys(form.fieldErrors.value)
  const known = [...Object.values(names), 'reward_type']
  const odd = refused.find((name) => !known.includes(name.replace(/\.(amount|currency)$/, '')))
  return odd ? form.fieldError(odd) : refused.length ? null : form.error.value
})

const saved = ref(false)
const isDirty = computed(() => !saved.value && (Object.values(invalid).some(Boolean) || Object.keys(changedFields({ ...draft }, filled)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)
const unsure = ref(false)

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('[type="submit"]'))?.focus()
}
const isAsSent = (input: CardSettingsInput): boolean => !!props.card.settings && !Object.keys(changedFields(input, props.card.settings)).length
async function save(): Promise<void> {
  if (form.pending.value || saved.value) return
  checked.value = true
  if (Object.values(problems.value).some(Boolean)) return toFirstError()
  unsure.value = false
  const input = cardSettingsInput(draft, currency.value)
  const { ok, value } = await form.run(async () => {
    try {
      return (await api.put<ApiData<Card>>(`/accounts/${props.card.account.id}/card`, input)).data
    } catch (cause) {
      if (isBehind(cause) && stillHere()) {
        await props.reload()
        await nextTick()
        // It was saved after all.
        if (isAnswerLost(cause) && isAsSent(input)) return props.card
      }
      unsure.value = isAnswerLost(cause)
      throw cause
    }
  })
  if (!stillHere()) return
  if (!ok) return toFirstError()
  saved.value = true
  emit('saved', value)
}
</script>

<template>
  <form ref="element" class="flex max-w-xl flex-col gap-[22px]" novalidate autocomplete="off" data-testid="card-settings-form" @submit.prevent="save">
    <UiCard :title="t('cards.settings.agreed')">
      <div class="flex flex-col gap-4">
        <MoneyInput v-model="draft.limit" v-model:invalid="invalid.limit" :currency="currency" :label="t('cards.settings.limit')" name="limit" required :error="problem('limit')" />
        <div class="grid items-start gap-4 sm:grid-cols-2">
          <UiInput v-model="draft.statementDay" :label="t('cards.settings.statement_day')" :hint="t('cards.settings.day_hint')" name="statement_day" inputmode="numeric" required autocomplete="off" :error="problem('statementDay')" />
          <UiInput v-model="draft.dueDay" :label="t('cards.settings.due_day')" :hint="t('cards.settings.due_hint')" name="due_day" inputmode="numeric" required autocomplete="off" :error="problem('dueDay')" />
        </div>
        <UiInput v-model="draft.least" :label="t('cards.settings.least')" :hint="t('cards.settings.least_hint')" name="least" inputmode="decimal" dir="ltr" required autocomplete="off" :error="problem('least')" />
      </div>
    </UiCard>

    <UiCard :title="t('cards.settings.costs')" :description="t('cards.settings.costs_text')">
      <div class="flex flex-col gap-4">
        <UiInput v-model="draft.interest" :label="t('cards.settings.interest')" :hint="t('cards.settings.interest_hint')" name="interest" inputmode="decimal" dir="ltr" autocomplete="off" :error="problem('interest')" />
        <MoneyInput v-model="draft.lateFee" v-model:invalid="invalid.lateFee" :currency="currency" :label="t('cards.settings.late_fee')" name="late_fee" :error="problem('lateFee')" />
        <div class="grid items-start gap-4 sm:grid-cols-2">
          <MoneyInput v-model="draft.annualFee" v-model:invalid="invalid.annualFee" :currency="currency" :label="t('cards.settings.annual_fee')" name="annual_fee" :error="problem('annualFee')" />
          <UiSelect v-if="draft.annualFee" v-model="draft.annualMonth" :label="t('cards.settings.annual_month')" :placeholder="t('cards.settings.choose_month')" :options="months" name="annual_month" required :error="problem('annualMonth')" />
        </div>
        <UiInput v-model="draft.cashFee" :label="t('cards.settings.cash_fee')" :hint="t('cards.settings.cash_hint')" name="cash_fee" inputmode="decimal" dir="ltr" autocomplete="off" :error="problem('cashFee')" />
      </div>
    </UiCard>

    <UiCard :title="t('cards.settings.back')">
      <div class="grid items-start gap-4 sm:grid-cols-2">
        <UiSelect v-model="draft.reward as string" :label="t('cards.settings.reward')" :options="rewards" name="reward" :error="form.fieldError('reward_type')" />
        <UiInput v-if="draft.reward !== 'none'" v-model="draft.rewardRate" :label="t(`cards.settings.rate.${draft.reward}`)" :hint="t(`cards.settings.rate_hint.${draft.reward}`)" name="reward_rate" inputmode="decimal" dir="ltr" autocomplete="off" :error="problem('rewardRate')" />
      </div>
    </UiCard>

    <p v-if="card.settings" class="text-caption text-muted">{{ t('cards.settings.from_now') }}</p>
    <UiNotice v-if="unsure" kind="attention" data-testid="settings-unsure">{{ t('transactions.unsure.change') }}</UiNotice>
    <UiNotice v-else-if="otherError" kind="danger" data-testid="settings-error">{{ otherError }}</UiNotice>
    <div class="flex flex-wrap gap-3">
      <UiButton type="submit" :loading="form.pending.value" data-testid="settings-save">{{ t('common.save') }}</UiButton>
      <UiButton v-if="cancels" variant="secondary" :disabled="form.pending.value" data-testid="settings-cancel" @click="emit('cancel')">{{ t('common.cancel') }}</UiButton>
    </div>
    <UnsavedQuestion :guard="guard" />
  </form>
</template>
