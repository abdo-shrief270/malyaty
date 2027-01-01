<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Scenario, ScenarioAdjustment, ScenarioView } from '../types/planning'

// One change to try: buy something, a new monthly cost, or something that repeats at another amount or not at all. What it
// would do is shown while somebody types; keeping it is a second step, and nothing in it is recorded anywhere. What another
// app kept with several changes has its changes as a list, and only its name can be changed here.
//
//   scenario   one that is kept already; null for a new one
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ scenario: Scenario | null; currency: string; months: number }>()
const emit = defineEmits<{ saved: [scenario: Scenario]; behind: []; delete: [] }>()

const { t, locale } = useI18n()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { today } = useExchangeRates()
const { monthText, outcomeText, ignoredText, adjustmentText } = useScenarioText()
const form = useFormSubmit()
const sender = useOncePost()
const stillHere = useStillHere()
const id = useId()

const presets = ['purchase', 'monthly', 'repeating'] as const
type Preset = (typeof presets)[number]
const allowed = computed(() => presets.filter((preset) => preset !== 'repeating' || can('scheduled.view')))
const isList = computed(() => (props.scenario?.adjustments.length ?? 0) > 1)
const maySave = computed(() => (props.scenario ? props.scenario.can.update : can('planning.create')))
const isReadOnly = computed(() => !!props.scenario && !props.scenario.can.update)

const fresh = () => {
  const only = props.scenario?.adjustments[0]
  const isItem = only?.type === 'change_item' || only?.type === 'leave_out'
  return {
    preset: (only ? (isItem ? 'repeating' : only.type) : 'purchase') as Preset,
    title: (only && 'title' in only ? only.title : null) ?? '',
    amount: only && 'amount' in only ? only.amount.amount : (null as number | null),
    day: only && 'on' in only ? only.on : today.value,
    item: isItem ? only.item_id : '',
    stops: only?.type === 'leave_out',
    month: only?.type === 'change_item' ? only.from : budgetMonthOf(today.value),
    name: props.scenario?.name ?? '',
  }
}
type Fields = ReturnType<typeof fresh>
const draft = reactive<Fields>(fresh())
const filled = shallowRef<Fields>(fresh())
const amountInvalid = ref(false)
const dayIncomplete = ref(false)
const checked = ref(false)
const round = ref(0)
/** Somebody chose the name; until then it follows what is typed. */
const isNamed = ref(false)

// --- what repeats --------------------------------------------------------------------------------------------------------
interface Repeating {
  id: string
  title: string
  amount: { amount: number; currency: string }
}
const items = shallowRef<Repeating[] | null>(null)
const itemsFailed = ref(false)
async function loadItems(): Promise<void> {
  itemsFailed.value = false
  try {
    const found: Repeating[] = []
    let cursor: string | null = null
    do {
      const answer: { data: Repeating[]; meta: { next_cursor: string | null } } = await api.get('/scheduled-items', { query: { limit: 100, cursor, filter: { status: 'active' } } })
      found.push(...answer.data)
      cursor = answer.meta.next_cursor
    } while (cursor && found.length < 500)
    items.value = found
  } catch {
    itemsFailed.value = true
  }
}
watch(
  () => open.value && draft.preset === 'repeating' && !isList.value,
  (isWanted) => isWanted && !items.value && void loadItems(),
)
const item = computed(() => items.value?.find((one) => one.id === draft.item) ?? null)
const itemChoices = computed(() => {
  const known = (items.value ?? []).map((one) => ({ value: one.id, label: `${one.title} (${bare(formatMoney(one.amount.amount, one.amount.currency, locale.value))})` }))
  // It had it already, and may keep it.
  const own = props.scenario?.items.find((one) => one.id === filled.value.item)
  return filled.value.item && !known.some((choice) => choice.value === filled.value.item) ? [{ value: filled.value.item, label: own?.title ?? t('planning.missing_item') }, ...known] : known
})
const monthChoices = computed(() => {
  const now = budgetMonthOf(today.value)
  const ahead = Array.from({ length: 12 }, (_, count) => addBudgetMonths(now, count))
  return (ahead.includes(filled.value.month) ? ahead : [filled.value.month, ...ahead]).map((value) => ({ value, label: budgetMonthName(value, locale.value) }))
})
const bare = (text: string): string => text.replace(/[\u2066-\u2069]/g, '')

// --- what is typed -------------------------------------------------------------------------------------------------------
const currency = computed(() => {
  const only = props.scenario?.adjustments[0]
  if (draft.preset === 'repeating') return item.value?.amount.currency ?? (only?.type === 'change_item' ? only.amount.currency : props.currency)
  return only && 'amount' in only && only.type === draft.preset ? only.amount.currency : props.currency
})
const hasAmount = computed(() => draft.preset !== 'repeating' || !draft.stops)
const hasDay = computed(() => draft.preset !== 'repeating')
const problems = computed(() => ({
  item: draft.preset === 'repeating' && !draft.item ? t('planning.form.missing_item') : null,
  amount: !hasAmount.value ? null : amountInvalid.value ? t('currency.money.number') : draft.amount === null ? t('transactions.form.missing.amount') : draft.amount <= 0 ? t('transactions.form.missing.zero') : draft.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null,
  day: !hasDay.value ? null : dayIncomplete.value || !isEntryDay(draft.day) ? t('transactions.form.missing.day') : draft.preset === 'purchase' && draft.day < today.value ? t('planning.form.day_passed') : null,
}))
const isComplete = computed(() => Object.values(problems.value).every((problem) => !problem))

const adjustment = computed<ScenarioAdjustment | null>(() => {
  if (!isComplete.value) return null
  const title = draft.title.trim() || null
  const amount = { amount: draft.amount!, currency: currency.value }
  const before = props.scenario?.adjustments[0]
  if (draft.preset === 'purchase') return { type: 'purchase', title, on: draft.day, amount }
  if (draft.preset === 'monthly') return { type: 'monthly', title, direction: before?.type === 'monthly' ? before.direction : 'out', on: draft.day, amount }
  return draft.stops ? { type: 'leave_out', item_id: draft.item } : { type: 'change_item', item_id: draft.item, from: draft.month, amount }
})
const adjustments = computed(() => (isList.value ? props.scenario!.adjustments : adjustment.value ? [adjustment.value] : null))

/** "Buy a phone for 15,000 in March" */
const suggestion = computed(() => {
  const now = adjustment.value
  if (!now) return ''
  const title = (draft.preset === 'repeating' ? (item.value?.title ?? props.scenario?.items.find((one) => one.id === draft.item)?.title) : draft.title.trim()) || t('planning.something')
  const amount = 'amount' in now ? (now.amount.currency === props.currency ? moneyParts(now.amount.amount, now.amount.currency, locale.value).number : bare(formatMoney(now.amount.amount, now.amount.currency, locale.value))) : ''
  return t(`planning.names.${now.type}`, { title, amount, month: 'on' in now ? monthText(budgetMonthOf(now.on)) : '' }).slice(0, 150)
})
const name = computed({
  get: () => (isNamed.value ? draft.name : suggestion.value),
  set: (value: string) => {
    isNamed.value = true
    draft.name = value
  },
})

watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    filled.value = fresh()
    Object.assign(draft, filled.value)
    amountInvalid.value = dayIncomplete.value = checked.value = false
    isNamed.value = !!props.scenario
    items.value = null
    form.clear()
    round.value += 1
  },
  { immediate: true },
)
watch(() => draft.day, () => (dayIncomplete.value = false))
watch(() => draft.item, () => {
  // The amount it has now is where somebody starts.
  if (item.value) draft.amount = item.value.amount.amount
})

// --- what it would do ----------------------------------------------------------------------------------------------------
const outcome = shallowRef<ScenarioView | null>(null)
const look = ref<'idle' | 'waiting' | 'failed'>('idle')
let looks = 0
let timer: ReturnType<typeof setTimeout> | undefined
async function preview(): Promise<void> {
  const call = ++looks
  try {
    const { data } = await api.post<ApiData<ScenarioView>>('/scenarios/preview', { adjustments: adjustments.value, months: props.months })
    if (call !== looks) return
    outcome.value = data
    look.value = 'idle'
  } catch {
    if (call === looks) look.value = 'failed'
  }
}
watch(
  () => (open.value && adjustments.value ? JSON.stringify([adjustments.value, round.value]) : null),
  (now) => {
    clearTimeout(timer)
    looks += 1
    outcome.value = null
    look.value = now ? 'waiting' : 'idle'
    if (now) timer = setTimeout(() => void preview(), 400)
  },
  { immediate: true },
)
onBeforeUnmount(() => clearTimeout(timer))
const sentences = computed(() => (outcome.value ? [...(outcome.value.ignored.length < (adjustments.value?.length ?? 0) ? [outcomeText({ lowest: outcome.value.lowest_with_changes, difference: outcome.value.difference })] : []), ...ignoredText(outcome.value)] : []))

// --- keeping it ----------------------------------------------------------------------------------------------------------
const isDirty = computed(() => open.value && !isReadOnly.value && (amountInvalid.value || Object.keys(changedFields({ ...draft }, filled.value)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)
const problem = (field: keyof typeof problems.value): string | undefined => (checked.value && !isList.value ? problems.value[field] : null) ?? undefined
const otherError = computed(() => Object.entries(form.fieldErrors.value).find(([field]) => field !== 'name')?.[1][0] ?? (form.fieldError('name') ? null : form.error.value))

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('input, select'))?.focus()
}
async function save(): Promise<void> {
  if (form.pending.value || !maySave.value) return
  checked.value = true
  dayIncomplete.value = element.value?.querySelector<HTMLInputElement>('[name="day"]')?.validity?.badInput ?? false
  if (!adjustments.value) return toFirstError()
  const before = props.scenario
  const input = { name: name.value.trim() || suggestion.value, adjustments: adjustments.value }
  const { ok, value } = await form.run(async () => {
    try {
      if (!before) return (await sender.post<ApiData<Scenario>>('/scenarios', input)).data
      const isSame = JSON.stringify(before.adjustments) === JSON.stringify(input.adjustments)
      return (await api.patch<ApiData<Scenario>>(`/scenarios/${before.id}`, isSame ? { name: input.name } : input)).data
    } catch (cause) {
      if (isBehind(cause) && stillHere()) emit('behind')
      throw cause
    }
  })
  if (!stillHere()) return
  if (!ok) return toFirstError()
  open.value = false
  emit('saved', value)
}
function saveAsNew(): void {
  sender.renew()
  void save()
}
const field = 'min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink'
</script>

<template>
  <GuardedDialog v-model:open="open" :title="t(scenario ? 'planning.form.change' : 'planning.form.title')" :description="t('planning.text')" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" :key="round" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="scenario-form" @submit.prevent="save">
      <ul v-if="isList" class="flex list-disc flex-col gap-1 ps-5 text-body text-ink" data-testid="scenario-changes">
        <li v-for="(change, index) in scenario!.adjustments" :key="index">{{ adjustmentText(change, scenario!.items) }}</li>
      </ul>
      <fieldset v-else :disabled="isReadOnly" class="flex min-w-0 flex-col gap-4">
        <div class="flex flex-wrap gap-2" role="group" :aria-label="t('planning.form.what')" data-testid="presets">
          <CategoryFilterChip v-for="preset in allowed" :key="preset" :label="t(`planning.presets.${preset}`)" :pressed="draft.preset === preset" :data-preset="preset" @click="draft.preset = preset" />
        </div>
        <template v-if="draft.preset === 'repeating'">
          <UiNotice v-if="itemsFailed" kind="attention">
            {{ t('states.error') }}
            <template #action><UiButton variant="secondary" size="sm" @click="loadItems">{{ t('states.retry') }}</UiButton></template>
          </UiNotice>
          <p v-else-if="items && !itemChoices.length" class="text-body text-muted" data-testid="no-items">{{ t('planning.form.no_items') }}</p>
          <UiSelect v-else v-model="draft.item" name="item" :label="t('planning.form.item')" :options="itemChoices" :placeholder="t(items ? 'planning.form.choose_item' : 'states.loading')" required :error="problem('item')" />
          <div class="flex flex-wrap gap-2" role="group" :aria-label="t('planning.form.how')">
            <CategoryFilterChip :label="t('planning.form.other_amount')" :pressed="!draft.stops" data-testid="item-changes" @click="draft.stops = false" />
            <CategoryFilterChip :label="t('planning.form.stops')" :pressed="draft.stops" data-testid="item-stops" @click="draft.stops = true" />
          </div>
        </template>
        <UiInput v-else v-model="draft.title" name="title" :label="t(`planning.form.titles.${draft.preset}`)" autocomplete="off" :maxlength="100" />
        <div v-if="hasAmount" class="grid items-start gap-4 sm:grid-cols-2">
          <MoneyInput :key="currency" v-model="draft.amount" v-model:invalid="amountInvalid" :currency="currency" :label="t(draft.preset === 'repeating' ? 'planning.form.new_amount' : draft.preset === 'monthly' ? 'planning.form.each_month' : 'planning.form.amount')" name="amount" required :error="problem('amount')" />
          <UiField v-if="hasDay" v-slot="{ id: dayId, describedBy, invalid }" :label="t(draft.preset === 'monthly' ? 'planning.form.first_day' : 'planning.form.day')" required :error="problem('day')">
            <input :id="dayId" v-model="draft.day" type="date" name="day" :min="draft.preset === 'purchase' ? today : FIRST_ENTRY_DAY" :max="LAST_ENTRY_DAY" aria-required="true" :aria-describedby="describedBy" :aria-invalid="invalid || undefined" :class="[field, invalid ? 'border-danger' : 'border-muted/70']">
          </UiField>
          <UiSelect v-else v-model="draft.month" name="month" :label="t('planning.form.from')" :options="monthChoices" />
        </div>
      </fieldset>

      <div class="min-h-[52px] rounded-tile bg-surface px-4 py-3 text-body" role="status" data-testid="scenario-preview">
        <template v-if="sentences.length">
          <p v-for="sentence in sentences" :key="sentence" class="text-ink first-letter:uppercase">{{ sentence }}</p>
        </template>
        <p v-else-if="look === 'failed'" class="flex flex-wrap items-center gap-x-3 text-attention">{{ t('planning.form.no_preview') }} <UiButton variant="secondary" size="sm" @click="preview">{{ t('states.retry') }}</UiButton></p>
        <p v-else class="text-muted">{{ t(look === 'waiting' ? 'planning.form.working' : 'planning.form.hint') }}</p>
      </div>

      <UiInput v-if="maySave" v-model="name" name="name" :label="t('planning.form.name')" autocomplete="off" :maxlength="150" :error="form.fieldError('name')" />
      <TransactionUnsure v-if="sender.unsure.value" :unsure="sender.unsure.value" :pending="form.pending.value" to="/app/ahead" words="planning.unsure" @again="saveAsNew" />
      <UiNotice v-if="otherError && !sender.isLast.value" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton v-if="scenario?.can.delete" variant="secondary" size="sm" icon="trash" class="me-auto" :disabled="form.pending.value" data-testid="scenario-delete" @click="emit('delete')">{{ t('common.delete') }}</UiButton>
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" @click="close">{{ t(maySave ? 'common.cancel' : 'planning.form.close') }}</UiButton>
      <UiButton v-if="maySave" type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="scenario-save">{{ t('planning.form.save') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
