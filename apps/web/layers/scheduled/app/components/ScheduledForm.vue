<script setup lang="ts">
import type { ApiData, Money } from '~/types/api'
import type { ScheduledFrequency, ScheduledItem, ScheduledItemInput, ScheduledKind, SchedulePreview, ScheduleInput } from '../types/scheduled'

// Adds something that repeats, or changes it (`item`). A change sends only what is different. As long as neither the rhythm
// nor the next day is touched, the days stay counted from the very first one, so that the 31st stays the 31st.
//
//   reload   gets the newest version into `item`: asked for when a change got no answer or was refused
const props = withDefaults(defineProps<{ item?: ScheduledItem | null; reload?: () => Promise<void> }>(), { item: null, reload: undefined })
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
  kind: item?.kind ?? ('recurring_expense' as ScheduledKind),
  title: item?.title ?? '',
  amount: item ? item.amount.amount : (null as number | null),
  account: item?.account.id ?? (null as string | null),
  category: item?.category?.id ?? (null as string | null),
  contact: item?.contact ?? null,
  mode: item?.posting_mode ?? ('confirm' as const),
  frequency: item?.schedule.frequency ?? ('monthly' as ScheduledFrequency),
  interval: item?.schedule.interval ?? 1,
  day: item ? (item.schedule.continues_on ?? '') : today.value,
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

const direction = computed(() => scheduledKinds[draft.kind])
// Money in never becomes money out.
const kinds = computed(() => kindsOf(props.item?.direction ?? null))
const isEstimate = computed(() => draft.kind === 'variable_bill')
let suggested = ''
watch(
  () => draft.kind,
  (now, before) => {
    // Categories are for money in or money out.
    if (scheduledKinds[now] !== scheduledKinds[before]) draft.category = null
    if (draft.title === suggested) draft.title = suggested = now === 'salary' ? t('scheduled.kinds.salary') : ''
  },
)

// --- account and amount ---------------------------------------------------------------------------------------------------
onMounted(() => void accounts.load())
watch(
  () => accounts.active.value.length > 0,
  (isThere) => {
    if (!isThere || draft.account || props.item) return
    draft.account = filled.account = lastAccount.first()
  },
  { immediate: true },
)
// Which day it is in the workspace is the API's to say, and it can take a moment.
watch(today, (now) => {
  if (props.item) return
  if (draft.day === filled.day) draft.day = now
  filled.day = now
})
const base = computed(() => workspace.value?.base_currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')
const currency = computed(() => accounts.find(draft.account)?.currency ?? (draft.account === props.item?.account.id ? props.item?.amount.currency : undefined) ?? base.value)
const amountInvalid = ref(false)
const emptied = ref(false)
watch(currency, (now, before) => {
  if (now === before) return
  emptied.value = draft.amount !== null
  draft.amount = props.item?.amount.currency === now ? props.item.amount.amount : null
  if (draft.amount !== null) emptied.value = false
  // The field starts over with the currency, and says nothing about it itself.
  amountInvalid.value = false
})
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
const units = computed(() => (['custom', 'weekly', 'monthly', 'quarterly', 'yearly'] as const).filter((unit) => unit !== 'quarterly' || props.item?.schedule.frequency === 'quarterly').map((value) => ({ value, label: t(`scheduled.units.${value}`) })))
const numberText = (field: 'interval' | 'times') =>
  computed({
    get: () => (draft[field] === null || Number.isNaN(draft[field]) ? '' : String(draft[field])),
    set: (text: string) => (draft[field] = text.trim() ? Number(westernDigits(text)) : (null as unknown as number)),
  })
const intervalText = numberText('interval')
const timesText = numberText('times')

/** Only the end can be another: the days stay as they are. */
const keepsDays = computed(() => !!props.item && isSameRhythm(props.item, draft))
const schedule = computed<ScheduleInput>(() => ({
  frequency: draft.frequency,
  interval: draft.interval,
  starts_on: keepsDays.value ? props.item!.schedule.starts_on : draft.day,
  ends_on: draft.ends === 'on' ? draft.ends_on : null,
  total_occurrences: draft.ends === 'after' ? draft.times : null,
}))

// --- what is wrong --------------------------------------------------------------------------------------------------------
const checked = ref(false)
const incomplete = reactive({ day: false, ends_on: false })
watch(() => draft.day, () => (incomplete.day = false))
watch(() => draft.ends_on, () => (incomplete.ends_on = false))
const isDay = (day: string): boolean => isEntryDay(day)
const problems = computed(() => ({
  title: draft.title.trim() ? null : t('scheduled.form.missing.title'),
  amount: amountInvalid.value ? t('currency.money.number') : draft.amount === null ? t('transactions.form.missing.amount') : draft.amount <= 0 ? t('transactions.form.missing.zero') : draft.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null,
  account: draft.account ? null : t('transactions.form.missing.account'),
  interval: isWholeUpTo(draft.interval, MAX_INTERVAL) ? null : t('scheduled.form.missing.interval', { most: MAX_INTERVAL }),
  day: incomplete.day || (!keepsDays.value && !isDay(draft.day)) ? t('transactions.form.missing.day') : !keepsDays.value && draft.day < today.value ? t('scheduled.form.missing.past') : null,
  ends_on: draft.ends !== 'on' ? null : incomplete.ends_on || !isDay(draft.ends_on) ? t('transactions.form.missing.day') : draft.ends_on < schedule.value.starts_on ? t('scheduled.form.missing.ends_before') : null,
  times: draft.ends !== 'after' || isWholeUpTo(draft.times, MAX_TIMES) ? null : t('scheduled.form.missing.times', { most: MAX_TIMES }),
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const shownNames = /^(title|amount(\..+)?|account_id|category_id|contact_id|posting_mode|kind|schedule\.(interval|starts_on|ends_on|total_occurrences))$/
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !shownNames.test(name))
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
const previewOf = computed(() => (problems.value.interval || problems.value.day || problems.value.ends_on || problems.value.times ? '' : JSON.stringify({ asked: schedule.value, kept: keepsDays.value ? props.item!.schedule : null })))
let timer: number | undefined
let asks = 0
watch(
  previewOf,
  (body) => {
    window.clearTimeout(timer)
    const ask = ++asks
    if (!body) return void (preview.value = null)
    timer = window.setTimeout(async () => {
      // It only helps: without an answer the form is just as good.
      const { asked, kept } = JSON.parse(body) as { asked: ScheduleInput; kept: ScheduledItem['schedule'] | null }
      const answer = await api.post<ApiData<SchedulePreview>>('/scheduled-items/preview', asked).catch(() => null)
      if (ask === asks) preview.value = answer && kept ? restOf(answer.data, kept) : (answer?.data ?? null)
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
const isDirty = computed(() => !saved.value && (amountInvalid.value || Object.keys(changedFields({ ...draft }, filled)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)
const unsureChange = ref(false)

const money = (): Money => ({ amount: draft.amount!, currency: currency.value })
const input = (): ScheduledItemInput => ({
  kind: draft.kind,
  title: draft.title.trim(),
  amount: money(),
  account_id: draft.account!,
  category_id: draft.category,
  contact_id: draft.contact?.id ?? null,
  posting_mode: isEstimate.value ? 'confirm' : draft.mode,
  schedule: schedule.value,
})
function changes(item: ScheduledItem): Partial<ScheduledItemInput> {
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

const create = async (): Promise<ScheduledItem> => (await sender.post<ApiData<ScheduledItem>>('/scheduled-items', input())).data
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
  if (Object.values(problems.value).some(Boolean)) return toFirstError()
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

const isAlone = computed(() => capabilities.value?.workspace.type === 'personal' && capabilities.value.limits.members?.used === 1)
const dayClasses = 'min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink'
</script>

<template>
  <form ref="element" class="flex max-w-xl flex-col gap-5" novalidate autocomplete="off" data-testid="scheduled-form" @submit.prevent="save">
    <fieldset>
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

    <UiInput v-model="draft.title" :label="t('scheduled.form.title')" :hint="t(`scheduled.form.title_hint.${direction}`)" name="title" required autocomplete="off" :maxlength="150" :error="problem('title', 'title')" />
    <div>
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
      <UiNotice v-if="emptied && draft.amount === null" class="mt-3" data-testid="asks-again">{{ t('transactions.form.currency_changed') }}</UiNotice>
    </div>
    <AccountPicker v-model="draft.account" data-field="account" :label="t(`scheduled.form.account.${direction}`)" required :error="problem('account', 'account_id')" />

    <fieldset class="flex flex-col gap-5 rounded-tile bg-surface p-4">
      <legend class="sr-only">{{ t('scheduled.form.when') }}</legend>
      <UiSelect v-model="often" :label="t('scheduled.form.often')" :options="oftenChoices" name="often" />
      <div v-if="isOther" class="grid grid-cols-2 items-start gap-3">
        <UiInput v-model="intervalText" :label="t('scheduled.form.every')" name="interval" inputmode="numeric" required :error="problem('interval', 'schedule.interval')" />
        <UiSelect v-model="draft.frequency as string" :label="t('scheduled.form.unit')" :options="units" name="unit" />
      </div>
      <UiField v-slot="{ id: field, describedBy, invalid }" :label="t(item ? 'scheduled.form.next_day' : 'scheduled.form.first_day')" :hint="item ? undefined : t('scheduled.form.first_day_hint')" :error="problem('day', 'schedule.starts_on')" :required="!keepsDays">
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
    </fieldset>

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

    <CategoryPicker v-if="can('categories.view')" :key="direction" v-model="draft.category" :kind="direction === 'inflow' ? 'income' : 'expense'" :label="t('scheduled.form.category')" :error="form.fieldError('category_id')" />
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
    <UnsavedQuestion :guard="guard" />
  </form>
</template>
