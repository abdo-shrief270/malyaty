<script setup lang="ts">
import type { ApiData, Money } from '~/types/api'
import type { PlanKind, PreviewInput, ScheduledFrequency, ScheduledItem, ScheduledItemInput, ScheduledKind, SchedulePreview, ScheduleInput } from '../types/scheduled'
import type { PlanField } from '../composables/usePlanDraft'

// Adds something that repeats, or changes it (`item`). A change sends only what is different. As long as neither the rhythm
// nor the next day is touched, the days stay counted from the very first one, so that the 31st stays the 31st.
//
// What is paid in parts (a loan, instalments, a gam'eya) has terms of its own and every payment beside them. Once one of those is
// recorded the terms stay as they are, and only the name and the like can be another.
//
//   reload   gets the newest version into `item`: asked for when a change got no answer or was refused
//   card     adds instalments on this credit card, so neither the kind nor the account is asked for
const props = withDefaults(defineProps<{ item?: ScheduledItem | null; reload?: () => Promise<void>; card?: { id: string; firstDay: string } | null }>(), { item: null, reload: undefined, card: null })
const emit = defineEmits<{ saved: [item: ScheduledItem]; cancel: [] }>()

const { t, locale } = useI18n()
const api = useWorkspaceApi()
const { can, capabilities } = useCapabilities()
const { current: workspace } = useWorkspaces()
const { today } = useExchangeRates()
const accounts = useAccounts()
const lastAccount = useLastAccount()
const stillHere = useStillHere()
const form = useFormSubmit()
const sender = useOncePost()
const id = useId()

const fieldsOf = (item: ScheduledItem | null) => ({
  ...planFieldsOf(item),
  kind: item?.kind ?? ((props.card ? 'installment' : 'recurring_expense') as ScheduledKind),
  title: item?.title ?? '',
  amount: item ? item.amount.amount : (null as number | null),
  account: item?.account.id ?? props.card?.id ?? (null as string | null),
  category: item?.category?.id ?? (null as string | null),
  contact: item?.contact ?? null,
  // The bank takes the payments on a card by itself.
  mode: item?.posting_mode ?? (props.card ? ('auto' as const) : ('confirm' as const)),
  frequency: item?.schedule.frequency ?? ('monthly' as ScheduledFrequency),
  interval: item?.schedule.interval ?? 1,
  day: item ? ((item.plan ? item.schedule.starts_on : item.schedule.continues_on) ?? '') : (props.card?.firstDay ?? today.value),
  ends: item?.schedule.ends_on ? ('on' as const) : item?.schedule.total_occurrences ? ('after' as const) : ('never' as 'never' | 'on' | 'after'),
  ends_on: item?.schedule.ends_on ?? '',
  times: item?.schedule.total_occurrences ?? (null as number | null),
})
type Fields = ReturnType<typeof fieldsOf>
const draft = reactive<Fields>(fieldsOf(props.item))
let filled: Fields = fieldsOf(props.item)
watch(
  () => props.item,
  (item) => {
    if (!item) return
    const now = fieldsOf(item)
    followRecord(draft, filled, now)
    filled = now
  },
)

/** What it is for the API: on a credit card, instalments are a kind of their own. */
const planKind = computed<PlanKind | null>(() => {
  if (!isPlanKind(draft.kind)) return null
  const isOnCard = !!props.card || accounts.find(draft.account)?.type === 'credit_card'
  return !props.item && draft.kind === 'installment' && isOnCard ? 'card_installment' : draft.kind
})
const plan = usePlanDraft(draft, () => planKind.value)
const isFixed = computed(() => !!props.item?.plan?.is_fixed)
const directionOf = (kind: ScheduledKind) => (kind === 'loan' ? draft.way : isPlanKind(kind) ? 'outflow' : scheduledKinds[kind])
const direction = computed(() => directionOf(draft.kind))
// Money in never becomes money out, and what is paid in parts stays what it is.
const kinds = computed<ScheduledKind[]>(() => (props.item ? (props.item.plan ? [] : kindsOf(props.item.direction)) : props.card ? [] : [...kindsOf(null), ...planChoices]))
const isEstimate = computed(() => draft.kind === 'variable_bill')
let suggested = ''
watch(
  () => draft.kind,
  (now, before) => {
    // Categories are for money in or money out.
    if (directionOf(now) !== directionOf(before)) draft.category = null
    if (draft.title === suggested) draft.title = suggested = now === 'salary' || now === 'gameya' ? t(`scheduled.kinds.${now}`) : ''
  },
)
watch(
  () => draft.purchase,
  (purchase) => {
    if (draft.title === suggested) draft.title = suggested = purchase?.title.slice(0, 150) ?? ''
  },
)
// Its purchases are on one card.
watch(() => draft.account, () => (draft.purchase = null))

// --- account and amount ---------------------------------------------------------------------------------------------------
onMounted(() => void accounts.load())
watch(
  () => accounts.active.value.length > 0,
  (isThere) => {
    if (!isThere || draft.account || props.item || props.card) return
    draft.account = filled.account = lastAccount.first()
  },
  { immediate: true },
)
// Which day it is in the workspace is the API's to say, and it can take a moment.
watch(today, (now) => {
  if (props.item || props.card) return
  if (draft.day === filled.day) draft.day = now
  filled.day = now
})
const base = computed(() => workspace.value?.base_currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')
const currency = computed(() => accounts.find(draft.account)?.currency ?? (draft.account === props.item?.account.id ? props.item?.amount.currency : undefined) ?? base.value)
const amountInvalid = ref(false)
const emptied = ref(false)
watch(currency, (now, before) => {
  if (now === before) return
  emptied.value = draft.amount !== null || draft.principal !== null
  const own = props.item?.amount.currency === now ? fieldsOf(props.item) : null
  Object.assign(draft, { amount: own?.amount ?? null, principal: own?.principal ?? null, fee: own?.fee ?? null, price: null })
  if (draft.amount !== null) emptied.value = false
  // The fields start over with the currency, and say nothing about it themselves.
  amountInvalid.value = false
  Object.assign(plan.invalid, { principal: false, price: false, payment: false, fee: false })
})
const asksAmountAgain = computed(() => emptied.value && (draft.kind === 'loan' ? draft.principal === null : draft.amount === null))
const isPrivate = computed(() => accounts.find(draft.account)?.visibility === 'private')
/** What was private so far. */
const becomesShared = computed(() => props.item?.visibility === 'private' && accounts.find(draft.account)?.visibility === 'workspace')

// --- how often ------------------------------------------------------------------------------------------------------------
const isOther = ref(!usualRhythms.includes(rhythmKey(draft) as (typeof usualRhythms)[number]))
const often = computed({
  get: () => (isOther.value ? 'other' : rhythmKey(draft)),
  set: (key: string) => {
    isOther.value = key === 'other'
    if (!isOther.value) Object.assign(draft, rhythmOf(key))
  },
})
const oftenChoices = computed(() => [...usualRhythms.map((key) => ({ value: key, label: t(`scheduled.usual.${key.replace(':', '_')}`) })), { value: 'other', label: t('scheduled.usual.other') }])
const isMonthly = computed(() => !isOther.value && rhythmKey(draft) === 'monthly:1')
const units = computed(() => (['custom', 'weekly', 'monthly', 'quarterly', 'yearly'] as const).filter((unit) => unit !== 'quarterly' || props.item?.schedule.frequency === 'quarterly').map((value) => ({ value, label: t(`scheduled.units.${value}`) })))
const numberText = (field: 'interval' | 'times') =>
  computed({
    get: () => (draft[field] === null || Number.isNaN(draft[field]) ? '' : String(draft[field])),
    set: (text: string) => (draft[field] = text.trim() ? Number(westernDigits(text)) : (null as unknown as number)),
  })
const intervalText = numberText('interval')
const timesText = numberText('times')

/** Only the end can be another: the days stay as they are. */
const keepsDays = computed(() => !!props.item && (props.item.plan ? rhythmKey(draft) === rhythmKey(props.item.schedule) && draft.day === props.item.schedule.starts_on : isSameRhythm(props.item, draft)))
const schedule = computed<ScheduleInput>(() =>
  planKind.value
    ? planSchedule(props.item, draft, { frequency: draft.frequency, interval: draft.interval }, draft.day)
    : {
        frequency: draft.frequency,
        interval: draft.interval,
        starts_on: keepsDays.value ? props.item!.schedule.starts_on : draft.day,
        ends_on: draft.ends === 'on' ? draft.ends_on : null,
        total_occurrences: draft.ends === 'after' ? draft.times : null,
      },
)

// --- what is wrong --------------------------------------------------------------------------------------------------------
const checked = ref(false)
const incomplete = reactive({ day: false, ends_on: false })
watch(() => draft.day, () => (incomplete.day = false))
watch(() => draft.ends_on, () => (incomplete.ends_on = false))
const isDay = (day: string): boolean => isEntryDay(day)
const amountProblem = computed(() => (amountInvalid.value ? t('currency.money.number') : draft.amount === null ? t('transactions.form.missing.amount') : draft.amount <= 0 ? t('transactions.form.missing.zero') : draft.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null))
const ends = computed(() => (planKind.value ? 'never' : draft.ends))
const problems = computed(() => ({
  title: draft.title.trim() ? null : t('scheduled.form.missing.title'),
  amount: planKind.value ? null : amountProblem.value,
  account: !draft.account ? t('transactions.form.missing.account') : isFixed.value && currency.value !== props.item!.amount.currency ? t('scheduled.plan.missing.currency', { currency: currencyInText(props.item!.amount.currency, locale.value) }) : null,
  interval: isWholeUpTo(draft.interval, MAX_INTERVAL) ? null : t('scheduled.form.missing.interval', { most: MAX_INTERVAL }),
  day: incomplete.day || (!keepsDays.value && !isDay(draft.day)) ? t('transactions.form.missing.day') : !keepsDays.value && draft.day < today.value ? t('scheduled.form.missing.past') : null,
  ends_on: ends.value !== 'on' ? null : incomplete.ends_on || !isDay(draft.ends_on) ? t('transactions.form.missing.day') : draft.ends_on < schedule.value.starts_on ? t('scheduled.form.missing.ends_before') : null,
  times: ends.value !== 'after' || isWholeUpTo(draft.times, MAX_TIMES) ? null : t('scheduled.form.missing.times', { most: MAX_TIMES }),
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const planProblem = (field: PlanField, ...names: string[]): string | undefined => (checked.value ? plan.problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const hasProblem = computed(() => Object.values(problems.value).some(Boolean) || (!isFixed.value && Object.values(plan.problems.value).some(Boolean)))
const shownNames = computed(() =>
  isFixed.value
    ? /^(title|account_id|category_id|contact_id|posting_mode)$/
    : planKind.value
      ? /^(title|amount(\..+)?|account_id|category_id|contact_id|posting_mode|loan(\..+)?|paid_before|turn|fee(\..+)?|purchase_id|schedule\.(interval|starts_on|total_occurrences))$/
      : /^(title|amount(\..+)?|account_id|category_id|contact_id|posting_mode|kind|schedule\.(interval|starts_on|ends_on|total_occurrences))$/,
)
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !shownNames.value.test(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})
const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  // The button was off while it was sent, and lost the focus.
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('[type="submit"]'))?.focus()
}

// --- the next days, before it is saved ------------------------------------------------------------------------------------
const preview = shallowRef<SchedulePreview | null>(null)
/** Why these terms have no payments, as the API says it. */
const refusal = ref<string | null>(null)
const previewOf = computed(() => {
  if (isFixed.value || problems.value.interval || problems.value.day || problems.value.ends_on || problems.value.times) return ''
  if (!planKind.value) return JSON.stringify({ asked: schedule.value, kept: keepsDays.value ? props.item!.schedule : null })
  if (Object.values(plan.problems.value).some(Boolean)) return ''
  // `null` says no fee, which a preview has no word for.
  const { fee, amount, ...terms } = planTerms(planKind.value, draft, currency.value)
  const whatFor = plan.takesPurchase.value ? { purchase_id: draft.purchase!.id } : amount ? { amount } : {}
  const body: PreviewInput = { ...schedule.value, kind: planKind.value, ...whatFor, ...terms, ...(fee ? { fee } : {}) }
  return JSON.stringify({ asked: body, kept: null })
})
/** What all payments come to, where that is known: the last one takes what the others leave over. */
const whole = computed(() => {
  const own = props.item?.plan
  return own && !own.loan && draft.amount === props.item!.amount.amount && draft.count === own.count ? own.total.amount : null
})
const planPreview = computed(() => (preview.value?.plan ? (whole.value !== null && draft.count ? withWholePrice(preview.value, whole.value, draft.count) : preview.value) : null))
let timer: number | undefined
let asks = 0
watch(
  previewOf,
  (body) => {
    window.clearTimeout(timer)
    const ask = ++asks
    refusal.value = null
    if (!body) return void (preview.value = null)
    timer = window.setTimeout(async () => {
      const { asked, kept } = JSON.parse(body) as { asked: PreviewInput | ScheduleInput; kept: ScheduledItem['schedule'] | null }
      try {
        const answer = await api.post<ApiData<SchedulePreview>>('/scheduled-items/preview', asked)
        if (ask === asks) preview.value = kept ? restOf(answer.data, kept) : answer.data
      } catch (cause) {
        if (ask !== asks) return
        // It only helps: without an answer the form is just as good. That there are no such payments is worth a word.
        preview.value = null
        if (isApiError(cause) && cause.status === 422) refusal.value = Object.values(cause.fields)[0]?.[0] ?? null
      }
    }, 350)
  },
  { immediate: true },
)
onBeforeUnmount(() => {
  asks += 1
  window.clearTimeout(timer)
})
const shownDays = computed(() => (preview.value?.days ?? []).slice(0, 4).map((day) => formatDate(day, locale.value)))
const lastDay = computed(() => (preview.value?.last_on && preview.value.count ? t('scheduled.form.until', { count: preview.value.count, date: formatDate(preview.value.last_on, locale.value) }) : ''))

// --- saving -----------------------------------------------------------------------------------------------------------------
const saved = ref(false)
const isDirty = computed(() => !saved.value && (amountInvalid.value || Object.values(plan.invalid).some(Boolean) || Object.keys(changedFields({ ...draft }, filled)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)
const unsureChange = ref(false)

const money = (): Money => ({ amount: draft.amount!, currency: currency.value })
const input = (): ScheduledItemInput => {
  const kind = planKind.value
  return {
    kind: kind ?? draft.kind,
    title: draft.title.trim(),
    ...(kind ? planTerms(kind, draft, currency.value) : { amount: money() }),
    account_id: draft.account!,
    ...(hasOwnCategories(draft.kind) ? {} : { category_id: draft.category }),
    contact_id: draft.contact?.id ?? null,
    posting_mode: isEstimate.value ? 'confirm' : draft.mode,
    schedule: schedule.value,
  }
}
/** With a purchase in place of an amount. Its category and contact are taken over where none are sent. */
function newInput(): Partial<ScheduledItemInput> {
  const { amount, category_id: category, contact_id: contact, ...rest } = input()
  if (!plan.takesPurchase.value) return { amount, category_id: category, contact_id: contact, ...rest }
  return { ...rest, purchase_id: draft.purchase!.id, ...(category ? { category_id: category } : {}), ...(contact ? { contact_id: contact } : {}) }
}
/** What is different about something paid in parts. Of fixed terms nothing is sent. */
function planChanges(item: ScheduledItem): Partial<ScheduledItemInput> {
  const own = fieldsOf(item)
  const { frequency, interval, starts_on, ends_on, total_occurrences } = item.schedule
  const now: Partial<ScheduledItemInput> = isFixed.value ? { ...input(), ...Object.fromEntries(['amount', 'direction', 'loan', 'paid_before', 'turn', 'fee', 'schedule'].map((name) => [name, undefined])) } : input()
  const changed = changedFields(now, {
    kind: item.kind,
    title: item.title,
    ...planTerms(item.kind as PlanKind, own, item.amount.currency),
    account_id: item.account.id,
    ...(hasOwnCategories(item.kind) ? {} : { category_id: item.category?.id ?? null }),
    contact_id: item.contact?.id ?? null,
    posting_mode: item.posting_mode,
    schedule: { frequency, interval, starts_on, ends_on, total_occurrences },
  })
  // Without an amount the API would divide the old whole anew when there are more or fewer payments.
  if (!isFixed.value && item.kind !== 'loan' && draft.count !== own.count) changed.amount = now.amount
  return Object.fromEntries(Object.entries(changed).filter(([, value]) => value !== undefined))
}
function changes(item: ScheduledItem): Partial<ScheduledItemInput> {
  if (item.plan) return planChanges(item)
  const { frequency, interval, starts_on, ends_on, total_occurrences } = item.schedule
  return changedFields(input(), {
    kind: item.kind,
    title: item.title,
    amount: item.amount,
    account_id: item.account.id,
    category_id: item.category?.id ?? null,
    contact_id: item.contact?.id ?? null,
    posting_mode: item.posting_mode,
    schedule: { frequency, interval, starts_on, ends_on, total_occurrences },
  })
}

const create = async (): Promise<ScheduledItem> => (await sender.post<ApiData<ScheduledItem>>('/scheduled-items', newInput())).data
async function change(item: ScheduledItem): Promise<ScheduledItem> {
  const changed = changes(item)
  if (!Object.keys(changed).length) return item
  try {
    return (await api.patch<ApiData<ScheduledItem>>(`/scheduled-items/${item.id}`, changed)).data
  } catch (cause) {
    if (isBehind(cause) && stillHere()) {
      await props.reload?.()
      await nextTick()
      // It was saved after all.
      if (isAnswerLost(cause) && props.item && !Object.keys(changes(props.item)).length) return props.item
    }
    unsureChange.value = isAnswerLost(cause)
    throw cause
  }
}

async function save(): Promise<void> {
  if (form.pending.value || saved.value) return
  checked.value = true
  for (const name of ['day', 'ends_on'] as const) incomplete[name] = element.value?.querySelector<HTMLInputElement>(`[name="${name}"]`)?.validity?.badInput ?? false
  if (hasProblem.value) return toFirstError()
  unsureChange.value = false
  const { ok, value } = await form.run(() => (props.item ? change(props.item) : create()))
  if (!stillHere()) return
  if (!ok) return toFirstError()
  saved.value = true
  emit('saved', value)
}
/** Somebody looked, and it is not there: add it as something new. */
function saveAsNew(): void {
  sender.renew()
  void save()
}

/** A name that fits what it is. */
const titleHint = computed(() => t(draft.kind === 'loan' || draft.kind === 'gameya' ? `scheduled.form.title_hint.${draft.kind}` : planKind.value ? 'scheduled.form.title_hint.parts' : `scheduled.form.title_hint.${direction.value}`))
const isAlone = computed(() => capabilities.value?.workspace.type === 'personal' && capabilities.value.limits.members?.used === 1)
const dayClasses = 'min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink'
</script>

<template>
  <!-- With payments to show, they stand beside what is asked on a wide screen, and under it before the last questions on a phone. -->
  <form
    ref="element"
    class="grid items-start gap-5"
    :class="planKind && !isFixed ? 'xl:grid-cols-[minmax(0,36rem)_minmax(0,1fr)] xl:grid-rows-[auto_1fr] xl:gap-x-[22px]' : 'max-w-xl'"
    novalidate
    autocomplete="off"
    data-testid="scheduled-form"
    @submit.prevent="save"
  >
    <div class="flex max-w-xl min-w-0 flex-col gap-5">
      <fieldset v-if="kinds.length">
        <legend class="mb-1.5 text-body font-semibold text-ink">{{ t('scheduled.form.kind') }}</legend>
        <div class="grid gap-2 sm:grid-cols-2">
          <label
            v-for="kind in kinds"
            :key="kind"
            class="flex min-h-11 cursor-pointer items-center gap-3 rounded-field border px-4 py-2 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary"
            :class="draft.kind === kind ? 'border-primary bg-primary-soft' : 'border-muted/70 bg-ground'"
          >
            <input v-model="draft.kind" type="radio" name="kind" :value="kind" class="size-5 shrink-0 accent-primary outline-none">
            <span class="text-body text-ink">{{ t(`scheduled.kinds.${kind}`) }}</span>
          </label>
        </div>
        <p v-if="form.fieldError('kind')" role="alert" class="mt-1.5 text-caption font-semibold text-danger">{{ form.fieldError('kind') }}</p>
      </fieldset>

      <UiInput v-model="draft.title" :label="t('scheduled.form.title')" :hint="titleHint" name="title" required autocomplete="off" :maxlength="150" :error="problem('title', 'title')" />
      <div v-if="!planKind">
        <MoneyInput
          :key="currency"
          v-model="draft.amount"
          v-model:invalid="amountInvalid"
          :currency="currency"
          :label="t(isEstimate ? 'scheduled.form.estimate' : 'scheduled.form.amount')"
          :hint="isEstimate ? t('scheduled.form.estimate_hint') : undefined"
          name="amount"
          required
          :error="problem('amount', 'amount', 'amount.amount', 'amount.currency')"
        />
        <UiNotice v-if="asksAmountAgain" class="mt-3" data-testid="asks-again">{{ t('transactions.form.currency_changed') }}</UiNotice>
      </div>
      <AccountPicker v-if="!card" v-model="draft.account" data-field="account" :label="t(`scheduled.form.account.${direction}`)" required :error="problem('account', 'account_id')" />

      <UiCard v-if="item && isFixed" as="div" data-testid="terms-fixed">
        <p class="text-body text-ink">{{ t('scheduled.plan.fixed') }}</p>
        <SchedulePlanTerms :item="item" class="mt-2" />
      </UiCard>
      <template v-else-if="planKind">
        <UiNotice v-if="asksAmountAgain" data-testid="asks-again">{{ t('transactions.form.currency_changed') }}</UiNotice>
        <SchedulePlanFields v-model:draft="draft" :kind="planKind" :plan="plan" :currency="currency" :account="draft.account" :is-new="!item" :is-monthly="isMonthly" :problem="planProblem" />
      </template>

      <fieldset v-if="!isFixed" class="flex flex-col gap-5 rounded-tile bg-surface p-4">
        <legend class="sr-only">{{ t('scheduled.form.when') }}</legend>
        <template v-if="!card">
          <UiSelect v-model="often" :label="t('scheduled.form.often')" :options="oftenChoices" name="often" />
          <div v-if="isOther" class="grid grid-cols-2 items-start gap-3">
            <UiInput v-model="intervalText" :label="t('scheduled.form.every')" name="interval" inputmode="numeric" required :error="problem('interval', 'schedule.interval')" />
            <UiSelect v-model="draft.frequency as string" :label="t('scheduled.form.unit')" :options="units" name="unit" />
          </div>
        </template>
        <UiField
          v-slot="{ id: field, describedBy, invalid }"
          :label="t(planKind ? (draft.before ? 'scheduled.plan.next_payment' : 'scheduled.plan.first_payment') : item ? 'scheduled.form.next_day' : 'scheduled.form.first_day')"
          :hint="item ? undefined : t(card ? 'scheduled.plan.card_day_hint' : 'scheduled.form.first_day_hint')"
          :error="problem('day', 'schedule.starts_on')"
          :required="!keepsDays"
        >
          <input
            :id="field"
            v-model="draft.day"
            type="date"
            name="day"
            :min="today"
            :max="LAST_ENTRY_DAY"
            :aria-describedby="describedBy"
            :aria-invalid="invalid || undefined"
            :class="[dayClasses, invalid ? 'border-danger' : 'border-muted/70']"
          >
        </UiField>
        <template v-if="!planKind">
          <UiSelect v-model="draft.ends as string" :label="t('scheduled.form.ends')" :options="(['never', 'on', 'after'] as const).map((value) => ({ value, label: t(`scheduled.ends.${value}`) }))" name="ends" />
          <UiField v-if="draft.ends === 'on'" v-slot="{ id: field, describedBy, invalid }" :label="t('scheduled.form.last_day')" :error="problem('ends_on', 'schedule.ends_on')" required>
            <input
              :id="field"
              v-model="draft.ends_on"
              type="date"
              name="ends_on"
              :min="keepsDays ? schedule.starts_on : draft.day || today"
              :max="LAST_ENTRY_DAY"
              :aria-describedby="describedBy"
              :aria-invalid="invalid || undefined"
              :class="[dayClasses, invalid ? 'border-danger' : 'border-muted/70']"
            >
          </UiField>
          <UiInput
            v-if="draft.ends === 'after'"
            v-model="timesText"
            :label="t('scheduled.form.times')"
            :hint="item ? t('scheduled.form.times_from', { date: formatDate(schedule.starts_on, locale) }) : undefined"
            name="times"
            inputmode="numeric"
            required
            :error="problem('times', 'schedule.total_occurrences')"
          />
          <div v-if="preview" role="status" class="text-body text-muted" data-testid="preview">
            <p v-if="shownDays.length">
              {{ t('scheduled.form.days') }}
              <span v-for="(day, index) in shownDays" :key="day" class="text-ink">{{ index ? ' · ' : '' }}<span class="whitespace-nowrap">{{ day }}</span></span>
            </p>
            <p v-else>{{ t('scheduled.form.no_days') }}</p>
            <p v-if="lastDay">{{ lastDay }}</p>
          </div>
        </template>
      </fieldset>
      <MoneyInput
        v-if="planKind === 'card_installment' && !isFixed && !draft.before"
        :key="`fee ${currency}`"
        v-model="draft.fee"
        v-model:invalid="plan.invalid.fee"
        :currency="currency"
        :label="t('scheduled.plan.fee')"
        :hint="t('scheduled.plan.fee_hint')"
        name="fee"
        :error="planProblem('fee', 'fee', 'fee.amount', 'fee.currency')"
      />
    </div>

    <SchedulePlanPreview v-if="planKind && !isFixed" class="min-w-0 max-xl:max-w-xl xl:col-start-2 xl:row-span-2 xl:row-start-1" :preview="planPreview" :problem="refusal" :kind="planKind" :way="draft.way" :price="plan.isParts.value && !plan.takesPurchase.value ? draft.price : null" :item="item" />

    <div class="flex max-w-xl min-w-0 flex-col gap-5">
      <fieldset v-if="!isEstimate" :aria-describedby="`${id}-mode`">
        <legend class="mb-1.5 text-body font-semibold text-ink">{{ t('scheduled.form.mode') }}</legend>
        <div class="grid gap-2 sm:grid-cols-2">
          <label
            v-for="mode in (['confirm', 'auto'] as const)"
            :key="mode"
            class="flex min-h-11 cursor-pointer items-start gap-3 rounded-field border px-4 py-3 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary"
            :class="draft.mode === mode ? 'border-primary bg-primary-soft' : 'border-muted/70 bg-ground'"
          >
            <input v-model="draft.mode" type="radio" name="mode" :value="mode" class="mt-0.5 size-5 shrink-0 accent-primary outline-none">
            <span class="flex flex-col">
              <span class="text-body font-semibold text-ink">{{ t(`scheduled.modes.${mode}.title`) }}</span>
              <span class="text-caption text-muted">{{ t(`scheduled.modes.${mode}.hint`) }}</span>
            </span>
          </label>
        </div>
        <p v-if="form.fieldError('posting_mode')" role="alert" class="mt-1.5 text-caption font-semibold text-danger">{{ form.fieldError('posting_mode') }}</p>
      </fieldset>

      <CategoryPicker v-if="can('categories.view') && !hasOwnCategories(draft.kind)" :key="direction" v-model="draft.category" :kind="direction === 'inflow' ? 'income' : 'expense'" :label="t('scheduled.form.category')" :error="form.fieldError('category_id')" />
      <ContactPicker v-if="can('contacts.view')" v-model="draft.contact" :label="t('scheduled.form.contact')" :flow="direction === 'inflow' ? 'in' : 'out'" :error="form.fieldError('contact_id')" />

      <UiNotice v-if="becomesShared" kind="attention" data-testid="becomes-shared">{{ t('scheduled.form.becomes_shared') }}</UiNotice>
      <UiNotice v-else-if="isPrivate && !isAlone" data-testid="private-item">{{ t('scheduled.form.private') }}</UiNotice>
      <TransactionUnsure v-if="sender.unsure.value" :unsure="sender.unsure.value" :pending="form.pending.value" to="/app/scheduled" words="scheduled.unsure" @again="saveAsNew" />
      <UiNotice v-if="unsureChange" kind="attention" data-testid="unsure-change">{{ t('transactions.unsure.change') }}</UiNotice>
      <UiNotice v-else-if="otherError && !sender.isLast.value" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>

      <div class="flex flex-wrap gap-3">
        <UiButton type="submit" :loading="form.pending.value" data-testid="scheduled-save">{{ item ? t('common.save') : t('scheduled.form.add') }}</UiButton>
        <UiButton variant="secondary" :disabled="form.pending.value" data-testid="scheduled-cancel" @click="$emit('cancel')">{{ t('common.cancel') }}</UiButton>
      </div>
    </div>
    <UnsavedQuestion :guard="guard" />
  </form>
</template>
