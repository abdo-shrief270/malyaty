<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { ZakatCalendar, ZakatChoice, ZakatProfile, ZakatProfileInput } from '../types/zakat'

// How somebody's zakat is worked out: the day their year began, in the calendar they go by, what the nisab is measured by, and what
// counts. Only what was changed is sent. All of the choices are sent together, so an untouched list stays as it is.
const props = defineProps<{ profile: ZakatProfile }>()
const emit = defineEmits<{ saved: []; cancel: [] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const stillHere = useStillHere()
const { today } = useExchangeRates()
const { money, hijri, day } = useZakatText()
const form = useFormSubmit()

const counting = (choices: ZakatChoice[]): Record<string, boolean> => Object.fromEntries(choices.map((choice) => [choice.id, choice.counts]))
const startOf = (on: string | null) => (on ? hijriOf(on) : null)
const fieldsOf = ({ nisab_basis: nisab, calendar, hawl_starts_on: on, choices }: ZakatProfile) => {
  const date = startOf(on)
  return { nisab, calendar, day: on ?? '', hijriDay: String(date?.day ?? ''), hijriMonth: String(date?.month ?? ''), hijriYear: String(date?.year ?? ''), counts: counting(choices) }
}
const draft = reactive(fieldsOf(props.profile))
const now = hijriOf(today.value)

const years = computed(() => {
  const saved = startOf(props.profile.hawl_starts_on)?.year
  const latest = Array.from({ length: 6 }, (_, index) => now.year - index)
  return (saved && !latest.includes(saved) ? [...latest, saved] : latest).map((year) => ({ value: String(year), label: String(year) }))
})
const months = computed(() => Array.from({ length: 12 }, (_, index) => ({ value: String(index + 1), label: t(`zakat.hijri.months.${index + 1}`) })))
const days = Array.from({ length: 30 }, (_, index) => ({ value: String(index + 1), label: String(index + 1) }))

const isHijri = computed(() => draft.calendar === 'hijri')
/** What is chosen in the hijri fields: a day, none at all, or something that is no day. */
const chosen = computed<string | null | false>(() => {
  const parts = [draft.hijriDay, draft.hijriMonth, draft.hijriYear]
  if (parts.every((part) => !part)) return null
  return parts.every(Boolean) ? (dayOfHijri({ day: Number(draft.hijriDay), month: Number(draft.hijriMonth), year: Number(draft.hijriYear) }) ?? false) : false
})
const start = computed<string | null | false>(() => (isHijri.value ? chosen.value : draft.day ? (isEntryDay(draft.day) ? draft.day : false) : null))
/** The same day in the other calendar. */
const other = computed(() => (start.value ? (isHijri.value ? day(start.value) : hijri(hijriOf(start.value))) : null))
/** The day stays when somebody goes by the other calendar. */
function go(calendar: ZakatCalendar): void {
  const on = start.value
  draft.calendar = calendar
  if (!on) return
  const date = hijriOf(on)
  Object.assign(draft, { day: on, hijriDay: String(date.day), hijriMonth: String(date.month), hijriYear: String(date.year) })
}

const incomplete = ref(false)
watch(() => draft.day, () => (incomplete.value = false))
const checked = ref(false)
const problem = computed(() => {
  if (incomplete.value && !isHijri.value) return t('transactions.form.missing.day')
  if (start.value === false) return t(isHijri.value && draft.hijriDay && draft.hijriMonth && draft.hijriYear ? 'zakat.setup.no_such_day' : isHijri.value ? 'zakat.setup.whole_day' : 'transactions.form.missing.day')
  return start.value && start.value > today.value ? t('worth.form.day_to_come') : null
})
const dayError = computed(() => (checked.value ? problem.value : null) ?? form.fieldError('hawl_starts_on'))
const otherError = computed(() => {
  const odd = Object.keys(form.fieldErrors.value).find((name) => name !== 'hawl_starts_on')
  return odd ? form.fieldError(odd) : Object.keys(form.fieldErrors.value).length ? null : form.error.value
})

// --- what counts -------------------------------------------------------------------------------------------------------------
const groups = computed(() => [
  { key: 'have', choices: props.profile.choices.filter((choice) => !choice.is_deducted) },
  { key: 'owe', choices: props.profile.choices.filter((choice) => choice.is_deducted) },
].filter((group) => group.choices.length))
const isUsual = computed(() => props.profile.choices.every((choice) => draft.counts[choice.id] === choice.by_default))
function toUsual(): void {
  for (const choice of props.profile.choices) draft.counts[choice.id] = choice.by_default
  void keepFocusOn('[data-testid="zakat-choices"] input')
}
/** Of a loan that is paid off only what is to pay by today is taken off, which is not what is left of it. */
function about(choice: ZakatChoice): string {
  if (!choice.amount) return t('zakat.setup.no_amount')
  return choice.type === 'scheduled_item' ? t(`zakat.setup.${choice.is_deducted ? 'parts_owed' : 'parts_lent'}`, { amount: money(choice.amount) }) : money(choice.amount)
}

// --- saving ------------------------------------------------------------------------------------------------------------------
function changes(): ZakatProfileInput {
  const { nisab_basis: nisab, calendar, hawl_starts_on: on, choices } = props.profile
  const isOther = choices.some((choice) => draft.counts[choice.id] !== choice.counts)
  return {
    // The first time all of it is said: these are the choices from now on.
    ...(draft.nisab !== nisab || !props.profile.is_saved ? { nisab_basis: draft.nisab } : {}),
    ...(draft.calendar !== calendar || !props.profile.is_saved ? { calendar: draft.calendar } : {}),
    ...(start.value !== false && start.value !== on ? { hawl_starts_on: start.value } : {}),
    ...(isOther ? { choices: choices.filter((choice) => draft.counts[choice.id] !== choice.by_default).map(({ type, id }) => ({ type, id, counts: draft.counts[id]! })) } : {}),
  }
}
const saved = ref(false)
const unsure = ref(false)
const isDirty = computed(() => {
  if (saved.value) return false
  const before = fieldsOf(props.profile)
  return JSON.stringify(before) !== JSON.stringify({ ...draft })
})
const guard = useUnsavedGuard(() => isDirty.value)
const element = useTemplateRef<HTMLFormElement>('element')
const dayField = useTemplateRef<{ read: () => boolean }>('dayField')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('[type="submit"]'))?.focus()
}
async function save(): Promise<void> {
  if (form.pending.value || saved.value) return
  checked.value = true
  incomplete.value = dayField.value?.read() ?? false
  if (problem.value) return toFirstError()
  unsure.value = false
  const { ok } = await form.run(async () => {
    try {
      await api.put<ApiData<ZakatProfile>>('/zakat/profile', changes())
    } catch (cause) {
      // The same again does no harm.
      unsure.value = isAnswerLost(cause)
      throw cause
    }
  })
  if (!stillHere()) return
  if (!ok) return toFirstError()
  saved.value = true
  emit('saved')
}
</script>

<template>
  <form ref="element" class="flex flex-col gap-[18px] lg:gap-[22px]" novalidate autocomplete="off" data-testid="zakat-profile" @submit.prevent="save">
    <UiCard :title="t('zakat.setup.year')" :description="t('zakat.setup.year_text')">
      <div role="group" :aria-label="t('zakat.setup.calendar')" class="mb-4 flex flex-wrap gap-2">
        <CategoryFilterChip v-for="calendar in (['hijri', 'gregorian'] as const)" :key="calendar" :label="t(`zakat.setup.${calendar}`)" :pressed="draft.calendar === calendar" :data-calendar="calendar" @click="go(calendar)" />
      </div>
      <!-- The sentence about all three stands under them; the first one only carries the mark. -->
      <div v-if="isHijri" role="group" :aria-label="t('zakat.setup.began')" :aria-describedby="dayError ? 'zakat-day-error' : undefined" class="grid max-w-lg grid-cols-[minmax(0,2fr)_minmax(0,3fr)] items-start gap-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,3fr)_minmax(0,2fr)]">
        <UiSelect v-model="draft.hijriDay" :label="t('zakat.setup.day')" :options="days" placeholder="-" name="hijri_day" :error="dayError ? ' ' : undefined" />
        <UiSelect v-model="draft.hijriMonth" :label="t('zakat.setup.month')" :options="months" placeholder="-" name="hijri_month" />
        <UiSelect v-model="draft.hijriYear" :label="t('zakat.setup.in_year')" :options="years" placeholder="-" name="hijri_year" />
      </div>
      <div v-else class="max-w-xs">
        <WorthDayField ref="dayField" v-model="draft.day" :label="t('zakat.setup.began')" name="hawl_starts_on" :max="today" :error="dayError" />
      </div>
      <p v-if="isHijri && dayError" id="zakat-day-error" role="alert" class="mt-1.5 text-caption font-semibold text-danger" data-testid="zakat-day-error">{{ dayError }}</p>
      <p v-else-if="other" class="mt-2 text-caption text-muted" data-testid="other-calendar">{{ t('zakat.setup.is_day', { date: other }) }}</p>
      <p class="mt-2 text-caption text-muted">{{ t(`zakat.setup.rate_${draft.calendar}`) }}</p>
    </UiCard>

    <UiCard :title="t('zakat.nisab.title')" :description="t('zakat.setup.nisab_text')">
      <div role="group" :aria-label="t('zakat.nisab.title')" class="flex flex-wrap gap-2">
        <CategoryFilterChip v-for="basis in (['gold', 'silver'] as const)" :key="basis" :label="t(`zakat.setup.by_${basis}`)" :pressed="draft.nisab === basis" :data-nisab="basis" @click="draft.nisab = basis" />
      </div>
      <p class="mt-2 text-caption text-muted">{{ t(`zakat.setup.${draft.nisab}_text`) }}</p>
    </UiCard>

    <UiCard :title="t('zakat.setup.what')" :description="t('zakat.setup.what_text')" data-testid="zakat-choices">
      <template v-if="!isUsual" #action><UiButton variant="link" data-testid="to-usual" @click="toUsual">{{ t('zakat.setup.usual') }}</UiButton></template>
      <p v-if="!groups.length" class="text-body text-muted">{{ t('zakat.setup.nothing') }}</p>
      <div class="grid gap-x-8 gap-y-4 md:grid-cols-2">
        <fieldset v-for="group in groups" :key="group.key" class="min-w-0">
          <legend class="text-body font-semibold text-ink">{{ t(`zakat.setup.${group.key}`) }}</legend>
          <UiCheckbox v-for="choice in group.choices" :key="choice.id" v-model="draft.counts[choice.id]" :label="isolate(choice.name)" :hint="about(choice)" :name="choice.id" />
        </fieldset>
      </div>
    </UiCard>

    <p class="flex items-start gap-3 px-1 text-caption text-muted"><UiIcon name="info" :size="20" class="shrink-0" />{{ t('zakat.ask') }}</p>
    <UiNotice v-if="unsure" kind="attention" data-testid="zakat-unsure">{{ t('worth.form.unsure_change') }}</UiNotice>
    <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    <div class="flex flex-wrap gap-3">
      <UiButton type="submit" :loading="form.pending.value" data-testid="profile-save">{{ t('common.save') }}</UiButton>
      <UiButton variant="secondary" :disabled="form.pending.value" data-testid="profile-cancel" @click="$emit('cancel')">{{ t('common.cancel') }}</UiButton>
    </div>
    <UnsavedQuestion :guard="guard" />
  </form>
</template>
