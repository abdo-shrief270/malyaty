<script setup lang="ts">
import type { ApiData, Money } from '~/types/api'
import type { Holding, HoldingChanges, HoldingInput, HoldingType, PayoutFrequency } from '../types/holdings'

// Writes down something that is owned, or changes it (`holding`): only the fields of its kind. What it is worth today stands beside it and
// follows what is typed. Nothing moves in an account. A change sends only what is different.
//
//   start    the type it opens with
//   reload   gets the newest version into `holding`: asked for when a change got no answer or was refused
const props = withDefaults(defineProps<{ holding?: Holding | null; start?: HoldingType; reload?: () => Promise<void> }>(), { holding: null, start: 'gold', reload: undefined })
const emit = defineEmits<{ saved: [holding: Holding]; cancel: [] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const { can, capabilities } = useCapabilities()
const { current: workspace } = useWorkspaces()
const { today } = useExchangeRates()
const { money, reckoned, pays, basis } = useHoldingText()
const isAlone = useIsAlone()
const accounts = useAccounts()
const stillHere = useStillHere()
const form = useFormSubmit()
const sender = useOncePost()

const base = computed(() => workspace.value?.base_currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')
const fieldsOf = (holding: Holding | null) => ({
  type: holding?.type ?? props.start,
  name: holding?.name ?? '',
  currency: holding?.currency ?? (base.value as string | null),
  worth: null as number | null,
  grams: holding?.grams ?? '',
  karat: holding?.karat ?? 21,
  paid: holding?.purchase_amount?.amount ?? null,
  day: holding?.purchased_on ?? '',
  rate: holding?.return_rate ?? '',
  frequency: (holding?.payout?.frequency ?? '') as '' | PayoutFrequency,
  each: holding?.payout?.is_typed ? (holding.payout.amount?.amount ?? null) : null,
  account: holding?.payout?.account?.id ?? (null as string | null),
  ends: holding?.matures_on ?? '',
  isPlanned: holding?.payout ? holding.payout.status !== 'not_planned' : true,
  /** Null while nobody said so: what the type says counts. */
  counts: holding?.is_zakatable ?? (null as boolean | null),
  isPrivate: holding?.visibility === 'private',
})
type Fields = ReturnType<typeof fieldsOf>
const draft = reactive<Fields>(fieldsOf(props.holding))
const filled = shallowRef<Fields>(fieldsOf(props.holding))
watch(
  () => props.holding,
  (holding) => {
    if (!holding) return
    const now = fieldsOf(holding)
    followRecord(draft, filled.value, now)
    filled.value = now
  },
)

const group = computed(() => groupOfHolding(draft.type))
const isGold = computed(() => draft.type === 'gold')
const isSaving = computed(() => isSavingsHolding(draft.type))
const currency = computed(() => (isGold.value ? base.value : (draft.currency ?? base.value)))
const countsForZakat = computed({ get: () => draft.counts ?? (isGold.value || isSaving.value), set: (counts: boolean) => (draft.counts = counts) })
/** Chosen for the group it is in; a type typed before is not asked for again. */
function choose(next: (typeof holdingGroups)[number]): void {
  if (next !== group.value) draft.type = typesOfGroup[next][0]!
}

onMounted(() => void (can('accounts.view') && accounts.load()))
const account = computed(() => accounts.find(draft.account))
const mayHide = computed(() => !props.holding || props.holding.can.change_visibility)
/** In a workspace of one there is nobody to hide it from, so it is not asked. */
const asksPrivate = computed(() => mayHide.value && (!isAlone.value || props.holding?.visibility === 'private'))
const payingInto = computed(() => (isSaving.value && draft.frequency ? account.value : null))
/** What pays into a private account is as private as that. */
const isPrivate = computed(() => (asksPrivate.value || !mayHide.value || !payingInto.value ? draft.isPrivate : payingInto.value.visibility === 'private'))
const canPlan = computed(() => can('scheduled.create') && can('transactions.create'))

const prices = useMetalPrices()
const priceOpen = ref(false)
const gram = computed(() => prices.of('gold', draft.karat))
const grams = computed(() => readGrams(draft.grams))
const rate = computed(() => readReturnRate(draft.rate))

// --- worth today -----------------------------------------------------------------------------------------------------------
const invalid = reactive({ worth: false, paid: false, each: false })
const typed = (amount: number | null, isInvalid: boolean): Money | null => (amount !== null && amount >= 0 && !isInvalid ? { amount, currency: currency.value } : null)
const worth = computed<Money | null>(() => {
  if (isGold.value) return grams.value && gram.value?.price_per_gram ? goldWorth(grams.value, gram.value.price_per_gram) : null
  if (props.holding) return props.holding.worth.basis === 'purchase' ? typed(draft.paid, invalid.paid) : props.holding.worth.amount
  return isSaving.value ? typed(draft.paid, invalid.paid) : typed(draft.worth, invalid.worth)
})
/** What it pays each time, by what is typed or worked out of it. */
const workedOut = computed(() => {
  const put = typed(draft.paid, invalid.paid)
  return isSaving.value && draft.frequency && put && rate.value ? holdingPayoutOf({ put, rate: rate.value, frequency: draft.frequency, first: draft.day, last: draft.ends }) : null
})
const payout = computed(() => (isSaving.value && draft.frequency ? pays({ frequency: draft.frequency, amount: typed(draft.each || null, invalid.each) ?? workedOut.value }) : null))
const why = computed(() => {
  if (isGold.value) {
    if (!gram.value?.price_per_gram) return prices.data.value ? t('worth.price.unknown_gold') : null
    if (!grams.value) return t('worth.form.type_weight')
    return reckoned(grams.value, draft.karat, gram.value.price_per_gram, gram.value.price_on)
  }
  if (props.holding) return basis(props.holding)
  return worth.value ? t(isSaving.value ? 'worth.form.as_put' : 'worth.form.as_estimated') : t(isSaving.value ? 'worth.form.type_put' : 'worth.form.type_worth')
})

// --- what is wrong ---------------------------------------------------------------------------------------------------------
const dayFields = { day: useTemplateRef<{ read: () => boolean }>('dayField'), ends: useTemplateRef<{ read: () => boolean }>('endsField') }
const incomplete = reactive({ day: false, ends: false })
watch(() => draft.day, () => (incomplete.day = false))
watch(() => draft.ends, () => (incomplete.ends = false))
const checked = ref(false)

function ofAmount(amount: number | null, isInvalid: boolean, missing: string | null): string | null {
  if (isInvalid) return t('currency.money.number')
  if (amount === null) return missing
  return amount <= 0 ? t('transactions.form.missing.zero') : amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null
}
function ofAccount(): string | null {
  if (!draft.frequency || !account.value || (draft.account === filled.value.account && isPrivate.value === filled.value.isPrivate)) return null
  if (account.value.currency !== currency.value) return t('worth.form.account_currency', { currency: currency.value })
  return (account.value.visibility === 'private') === isPrivate.value ? null : t(isPrivate.value ? 'worth.form.account_shared' : 'worth.form.account_private')
}
const problems = computed(() => {
  const isNew = !props.holding
  const savings = isSaving.value
  return {
    name: draft.name.trim() ? null : t('worth.form.missing_name'),
    grams: !isGold.value || grams.value ? null : t(draft.grams.trim() ? 'worth.form.wrong_grams' : 'worth.form.missing_grams'),
    worth: isGold.value || savings || !isNew ? null : invalid.worth || draft.worth !== 0 ? ofAmount(draft.worth, invalid.worth, t('worth.form.missing_worth')) : null,
    currency: isGold.value || draft.currency ? null : t('worth.form.missing_currency'),
    paid: ofAmount(draft.paid, invalid.paid, savings ? t('worth.form.missing_put') : null),
    day: incomplete.day || (draft.day && !isEntryDay(draft.day)) ? t('transactions.form.missing.day') : draft.day > today.value ? t('worth.form.day_to_come') : null,
    rate: !savings || !draft.rate.trim() || rate.value ? null : t('worth.form.wrong_rate'),
    ends: !savings
      ? null
      : incomplete.ends || (draft.ends && !isEntryDay(draft.ends))
        ? t('transactions.form.missing.day')
        : !draft.ends
          ? draft.frequency === 'at_end' ? t('worth.form.missing_end') : null
          : isNew && draft.ends < today.value
            ? t('worth.form.end_passed')
            : draft.day && draft.ends <= draft.day ? t('worth.form.end_first') : null,
    each: savings && draft.frequency ? ofAmount(draft.each, invalid.each, null) : null,
    account: savings ? ofAccount() : null,
  }
})
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined =>
  (checked.value || (field === 'account' && !!draft.account) ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const shownNames = /^(name|grams|karat|worth(\..+)?|purchase_amount(\..+)?|purchased_on|return_rate|payout_frequency|payout_amount(\..+)?|payout_account_id|matures_on)$/
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !shownNames.test(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})
const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('[type="submit"]'))?.focus()
}

// --- saving ------------------------------------------------------------------------------------------------------------------
const saved = ref(false)
const isDirty = computed(() => {
  if (saved.value) return false
  const { type: _type, isPrivate: _isPrivate, ...start } = filled.value
  const { type: _chosen, isPrivate: isHidden, ...now } = draft
  return Object.values(invalid).some(Boolean) || Object.keys(changedFields(now, start as typeof now)).length > 0 || (asksPrivate.value && isHidden !== filled.value.isPrivate)
})
const guard = useUnsavedGuard(() => isDirty.value)
/** No answer came to a change: it may be made. */
const unsure = ref(false)

const moneyOf = (amount: number | null): Money | null => (amount === null ? null : { amount, currency: currency.value })
/** The fields of its type, as they are typed. `worth` is only for something new: later it is an estimate of its own. */
function input(): Partial<HoldingInput> {
  return {
    name: draft.name.trim(),
    ...(isGold.value ? { grams: grams.value!, karat: draft.karat } : {}),
    purchase_amount: moneyOf(draft.paid),
    purchased_on: draft.day || null,
    ...(isSaving.value
      ? {
          return_rate: rate.value,
          payout_frequency: draft.frequency || null,
          payout_amount: draft.frequency ? moneyOf(draft.each) : null,
          payout_account_id: draft.frequency ? draft.account : null,
          matures_on: draft.ends || null,
        }
      : {}),
    ...(can('zakat.view') && draft.counts !== null ? { is_zakatable: draft.counts } : {}),
    ...(mayHide.value ? { visibility: isPrivate.value ? ('private' as const) : ('workspace' as const) } : {}),
  }
}
function added(): Partial<HoldingInput> {
  const given = Object.fromEntries(Object.entries(input()).filter(([, value]) => value !== null)) as Partial<HoldingInput>
  const isPaying = isSaving.value && !!draft.frequency && !!draft.account
  return { type: draft.type, ...given, ...(isGold.value || isSaving.value ? {} : { worth: moneyOf(draft.worth)! }), ...(isPaying && canPlan.value ? { plan_payouts: draft.isPlanned } : {}) }
}
function changes(holding: Holding): HoldingChanges {
  const before = {
    name: holding.name,
    grams: holding.grams,
    karat: holding.karat,
    purchase_amount: holding.purchase_amount,
    purchased_on: holding.purchased_on,
    return_rate: holding.return_rate,
    payout_frequency: holding.payout?.frequency ?? null,
    payout_amount: holding.payout?.is_typed ? holding.payout.amount : null,
    payout_account_id: holding.payout?.account?.id ?? null,
    matures_on: holding.matures_on,
    is_zakatable: holding.is_zakatable,
    visibility: holding.visibility,
  }
  const different = changedFields(input() as typeof before, before) as HoldingChanges
  // Also when it could not be planned before, and what was missing for it is typed now.
  const isNowPossible = draft.isPlanned && holding.payout?.status !== 'planned' && Object.keys(different).length > 0
  return { ...different, ...(asksPlan.value && (draft.isPlanned !== filled.value.isPlanned || isNowPossible) ? { plan_payouts: draft.isPlanned } : {}) }
}
/** Something can be planned at all; without the module its page says what to do. */
const asksPlan = computed(() => isSaving.value && !!draft.frequency && canPlan.value && (!!draft.account || !!props.holding?.payout?.scheduled_item_id))

async function send(): Promise<Holding> {
  const { holding } = props
  if (!holding) return (await sender.post<ApiData<Holding>>('/holdings', added())).data
  const changed = changes(holding)
  if (!Object.keys(changed).length) return holding
  try {
    return (await api.patch<ApiData<Holding>>(`/holdings/${holding.id}`, changed)).data
  } catch (cause) {
    if (isBehind(cause) && stillHere()) {
      await props.reload?.()
      await nextTick()
      // It was saved after all.
      if (isAnswerLost(cause) && props.holding && !Object.keys(changes(props.holding)).length) return props.holding
    }
    unsure.value = isAnswerLost(cause)
    throw cause
  }
}
async function save(): Promise<void> {
  if (form.pending.value || saved.value) return
  checked.value = true
  for (const name of ['day', 'ends'] as const) incomplete[name] = dayFields[name].value?.read() ?? false
  if (Object.values(problems.value).some(Boolean)) return toFirstError()
  unsure.value = false
  const { ok, value } = await form.run(async () => {
    try {
      return await send()
    } catch (cause) {
      if (isApiError(cause) && cause.fields.payout_account_id) void accounts.refresh()
      throw cause
    }
  })
  if (!stillHere()) return
  if (!ok) return toFirstError()
  saved.value = true
  emit('saved', value)
}
function saveAsNew(): void {
  sender.renew()
  void save()
}
const frequencies = computed(() => (['monthly', 'quarterly', 'yearly', 'at_end'] as const).map((value) => ({ value, label: t(`worth.frequencies.${value}`) })))
</script>

<template>
  <div class="flex flex-col gap-[18px] lg:gap-[22px]">
    <div v-if="!holding" role="group" :aria-label="t('worth.form.what')" class="flex flex-wrap gap-2">
      <CategoryFilterChip v-for="choice in holdingGroups" :key="choice" :label="t(`worth.groups.${choice}`)" :pressed="group === choice" :disabled="form.pending.value" :data-group="choice" @click="choose(choice)" />
    </div>
    <div class="grid items-start gap-[18px] lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)] lg:gap-[22px]">
      <UiCard as="div">
        <form ref="element" class="flex flex-col gap-5" novalidate autocomplete="off" data-testid="holding-form" @submit.prevent="save">
          <div v-if="!holding && typesOfGroup[group].length > 1" role="group" :aria-label="t('worth.form.which')" class="flex flex-wrap gap-2">
            <CategoryFilterChip v-for="type in typesOfGroup[group]" :key="type" :label="t(`worth.types.${type}`)" :pressed="draft.type === type" :disabled="form.pending.value" :data-type="type" @click="draft.type = type" />
          </div>
          <UiInput v-model="draft.name" :label="t('worth.form.name')" :hint="draft.name ? undefined : t(`worth.form.name_hint.${group}`)" name="name" required autocomplete="off" :maxlength="150" :error="problem('name', 'name')" />

          <div v-if="isGold" class="grid items-start gap-5 sm:grid-cols-2">
            <UiInput v-model="draft.grams" :label="t('worth.form.grams')" name="grams" inputmode="decimal" dir="ltr" required autocomplete="off" :error="problem('grams', 'grams')" />
            <div role="group" :aria-label="t('worth.form.karat')" class="flex flex-col gap-1.5">
              <p class="text-body font-semibold text-ink" aria-hidden="true">{{ t('worth.form.karat') }}</p>
              <div class="flex min-h-11 flex-wrap items-center gap-2">
                <CategoryFilterChip v-for="karat in GOLD_KARATS" :key="karat" :label="String(karat)" :pressed="draft.karat === karat" :data-karat="karat" @click="draft.karat = karat" />
              </div>
              <p v-if="form.fieldError('karat')" role="alert" class="text-caption font-semibold text-danger">{{ form.fieldError('karat') }}</p>
            </div>
          </div>

          <div v-if="!isGold && (isSaving || !holding)" class="grid items-start gap-5 sm:grid-cols-2">
            <MoneyInput v-if="isSaving" key="put" v-model="draft.paid" v-model:invalid="invalid.paid" :currency="currency" :label="t('worth.form.put')" name="paid" required :error="problem('paid', 'purchase_amount', 'purchase_amount.amount', 'purchase_amount.currency')" />
            <MoneyInput v-else key="worth" v-model="draft.worth" v-model:invalid="invalid.worth" :currency="currency" :label="t('worth.form.worth')" :hint="t('worth.form.worth_hint')" name="worth" required :error="problem('worth', 'worth', 'worth.amount')" />
            <CurrencyPicker v-model="draft.currency" :label="t('worth.form.currency')" name="currency" required :disabled="!!holding" :hint="holding ? t('worth.form.currency_stays') : undefined" :error="problem('currency', 'worth.currency')" />
          </div>

          <div class="grid items-start gap-5 sm:grid-cols-2">
            <MoneyInput v-if="!isSaving" key="paid" v-model="draft.paid" v-model:invalid="invalid.paid" :currency="currency" :label="t('worth.form.paid')" :hint="t('worth.form.if_remembered')" name="paid" :error="problem('paid', 'purchase_amount', 'purchase_amount.amount', 'purchase_amount.currency')" />
            <WorthDayField ref="dayField" v-model="draft.day" :label="t(isSaving ? 'worth.form.started' : 'worth.form.day')" name="purchased_on" :max="today" :error="problem('day', 'purchased_on')" />
            <WorthDayField v-if="isSaving" ref="endsField" v-model="draft.ends" :label="t('worth.form.ends')" name="matures_on" :required="draft.frequency === 'at_end'" :error="problem('ends', 'matures_on')" />
          </div>

          <template v-if="isSaving">
            <div class="grid items-start gap-5 sm:grid-cols-2">
              <UiInput v-model="draft.rate" :label="t('worth.form.rate')" :hint="t('worth.form.rate_hint')" name="return_rate" inputmode="decimal" dir="ltr" autocomplete="off" :error="problem('rate', 'return_rate')" />
              <UiSelect v-model="draft.frequency" :label="t('worth.form.frequency')" :options="frequencies" :placeholder="t('worth.form.pays_nothing')" name="payout_frequency" :error="form.fieldError('payout_frequency')" />
            </div>
            <div v-if="draft.frequency" class="grid items-start gap-5 sm:grid-cols-2">
              <MoneyInput v-model="draft.each" v-model:invalid="invalid.each" :currency="currency" :label="t('worth.form.each')" :hint="workedOut ? t('worth.form.each_worked', { amount: money(workedOut) }) : t('worth.form.each_hint')" name="payout_amount" :error="problem('each', 'payout_amount', 'payout_amount.amount', 'payout_amount.currency')" />
              <AccountPicker v-if="can('accounts.view')" v-model="draft.account" :label="t('worth.form.account')" :error="problem('account', 'payout_account_id')" data-field="account" />
            </div>
            <UiCheckbox v-if="asksPlan" v-model="draft.isPlanned" :label="t('worth.form.plan')" :hint="t('worth.form.plan_hint')" name="plan_payouts" />
          </template>

          <div v-if="can('zakat.view') || asksPrivate" class="flex flex-col gap-3">
            <!-- The word first and the switch at the end of the line, as the settings of the app do. -->
            <UiSwitch v-if="can('zakat.view')" v-model="countsForZakat" :label="t('worth.form.zakat')" class="w-full flex-row-reverse justify-between" data-testid="for-zakat" />
            <div v-if="asksPrivate">
              <UiSwitch v-model="draft.isPrivate" :label="t('worth.form.private')" class="w-full flex-row-reverse justify-between" data-testid="only-me" />
              <p v-if="form.fieldError('visibility')" role="alert" class="text-caption font-semibold text-danger">{{ form.fieldError('visibility') }}</p>
            </div>
          </div>

          <UiNotice v-if="unsure" kind="attention" data-testid="holding-unsure">{{ t('worth.form.unsure_change') }}</UiNotice>
          <TransactionUnsure v-else-if="sender.unsure.value" :unsure="sender.unsure.value" :pending="form.pending.value" to="/app/worth" words="worth.unsure" @again="saveAsNew" />
          <UiNotice v-if="otherError && !unsure && !sender.isLast.value" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
          <div class="flex flex-wrap gap-3">
            <UiButton type="submit" :loading="form.pending.value" data-testid="holding-save">{{ holding ? t('common.save') : t('worth.form.add') }}</UiButton>
            <UiButton variant="secondary" :disabled="form.pending.value" data-testid="holding-cancel" @click="$emit('cancel')">{{ holding ? t('common.cancel') : t('worth.form.not_now') }}</UiButton>
          </div>
        </form>
      </UiCard>

      <UiCard :title="t('worth.form.today')" data-testid="worth-today">
        <div role="status" class="flex flex-col gap-2">
          <p v-if="worth" class="text-[2.125rem] leading-tight font-extrabold text-ink"><UiMoney v-bind="worth" class="max-w-full flex-wrap" /></p>
          <p v-if="isGold && prices.pending.value && !prices.data.value" class="text-body text-muted">{{ t('states.loading') }}</p>
          <p v-if="why" class="text-body text-muted">{{ why }}</p>
          <p v-if="payout" class="text-body text-ink" data-testid="pays">{{ payout }}</p>
        </div>
        <UiErrorState v-if="isGold && prices.error.value" :error="prices.error.value" @retry="prices.load()" />
        <template v-if="isGold && !prices.error.value">
          <p class="mt-3 text-caption text-muted" data-testid="world-price">{{ t(gram?.source === 'own' ? 'worth.price.is_own' : 'worth.price.is_world') }}</p>
          <UiButton v-if="can('holdings.manage')" variant="link" class="mt-1" data-testid="type-price" @click="priceOpen = true">{{ t('worth.price.type') }}</UiButton>
        </template>
        <p v-else-if="holding && !isGold && holding.worth.basis === 'estimate'" class="mt-3 text-caption text-muted">{{ t('worth.form.estimate_apart') }}</p>
      </UiCard>
    </div>
    <MetalPriceDialog v-if="isGold" v-model:open="priceOpen" :karat="draft.karat" @saved="prices.put" />
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
