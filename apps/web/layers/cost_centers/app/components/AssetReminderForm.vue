<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { AssetReminder, AssetReminderInput } from '../types/cost-centers'

// Something to remember: on a day, at an odometer, or whichever of both comes first; once, or again and again. Or it changes one
// (`reminder`): another day or odometer opens what is done or put off.
//
//   hasDistance   there is an odometer to go by
//   reload        gets the newest version into `reminder`: asked for when a change got no answer or was refused
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ costCenterId: string; reminder: AssetReminder | null; hasDistance: boolean; reload: () => Promise<void> }>()
const emit = defineEmits<{ saved: [reminder: AssetReminder]; remove: [] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const { capabilities } = useCapabilities()
const form = useFormSubmit()
const stillHere = useStillHere()
const { counted } = useWorkText()
const { number } = useAssetText()
const id = useId()

const fieldsOf = (reminder: AssetReminder | null) => ({
  title: reminder?.title ?? '',
  day: reminder?.due_on ?? '',
  odometer: reminder && reminder.due_odometer !== null ? number(reminder.due_odometer) : '',
  months: reminder?.repeat_months ? String(reminder.repeat_months) : '',
  distance: reminder?.repeat_distance ? number(reminder.repeat_distance) : '',
  amount: reminder?.amount?.amount ?? (null as number | null),
})
type Fields = ReturnType<typeof fieldsOf>
const draft = reactive<Fields>(fieldsOf(null))
const filled = shallowRef<Fields>(fieldsOf(null))
const amountInvalid = ref(false)
const dayIncomplete = ref(false)
const checked = ref(false)
const unsure = ref<'new' | 'change' | null>(null)
const opened = ref(0)
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    filled.value = fieldsOf(props.reminder)
    Object.assign(draft, filled.value)
    amountInvalid.value = dayIncomplete.value = checked.value = false
    unsure.value = null
    form.clear()
    opened.value += 1
  },
  { immediate: true },
)
watch(
  () => props.reminder,
  (reminder) => {
    if (!reminder || !open.value) return
    const now = fieldsOf(reminder)
    followRecord(draft, filled.value, now)
    filled.value = now
  },
)
watch(() => draft.day, () => (dayIncomplete.value = false))

const currency = computed(() => props.reminder?.amount?.currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')
const showsDistance = computed(() => props.hasDistance || !!filled.value.odometer)
const usualMonths = [1, 3, 6, 12, 24, 36]
const months = computed(() =>
  [...new Set([...usualMonths, ...(filled.value.months ? [Number(filled.value.months)] : [])])].sort((a, b) => a - b).map((count) => ({ value: String(count), label: counted('cost_centers.reminder.every_months', count) })),
)
const odometer = computed(() => readWholeNumber(draft.odometer, 1, MAX_ODOMETER))
const distance = computed(() => readWholeNumber(draft.distance, 1, MAX_REPEAT_DISTANCE))

const problems = computed(() => ({
  title: draft.title.trim() ? null : t('cost_centers.reminder.form.missing_title'),
  day: dayIncomplete.value || (draft.day && !isDueDay(draft.day)) ? t('transactions.form.missing.day') : draft.day || draft.odometer.trim() ? null : t(showsDistance.value ? 'cost_centers.reminder.form.missing_when' : 'transactions.form.missing.day'),
  odometer: draft.odometer.trim() && odometer.value === null ? t('cost_centers.log.missing.odometer') : null,
  distance: draft.odometer.trim() && draft.distance.trim() && distance.value === null ? t('cost_centers.log.missing.odometer') : null,
  amount: amountInvalid.value ? t('currency.money.number') : draft.amount === null ? null : draft.amount <= 0 ? t('transactions.form.missing.zero') : draft.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null,
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !/^(title|due_on|due_odometer|repeat_months|repeat_distance|amount(\..+)?)$/.test(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})

const isDirty = computed(() => open.value && (amountInvalid.value || Object.keys(changedFields({ ...draft }, filled.value)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('input'))?.focus()
}

/** How often is a question only about what has a first time. */
const input = (): AssetReminderInput => ({
  title: draft.title.trim(),
  due_on: draft.day || null,
  due_odometer: odometer.value,
  repeat_months: draft.day && draft.months ? Number(draft.months) : null,
  repeat_distance: odometer.value === null ? null : distance.value,
  amount: draft.amount === null ? null : { amount: draft.amount, currency: currency.value },
})
const changes = ({ title, due_on, due_odometer, repeat_months, repeat_distance, amount }: AssetReminder): Partial<AssetReminderInput> => changedFields(input(), { title, due_on, due_odometer, repeat_months, repeat_distance, amount })

async function send(): Promise<AssetReminder> {
  const { reminder } = props
  const path = `/cost-centers/${props.costCenterId}/reminders`
  if (reminder && !Object.keys(changes(reminder)).length) return reminder
  try {
    return (await (reminder ? api.patch<ApiData<AssetReminder>>(`${path}/${reminder.id}`, changes(reminder)) : api.post<ApiData<AssetReminder>>(path, input()))).data
  } catch (cause) {
    if (isBehind(cause) && stillHere()) {
      await props.reload()
      await nextTick()
      // It was saved after all.
      if (reminder && isAnswerLost(cause) && props.reminder && !Object.keys(changes(props.reminder)).length) return props.reminder
    }
    if (isAnswerLost(cause)) unsure.value = reminder ? 'change' : 'new'
    throw cause
  }
}
async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  dayIncomplete.value = element.value?.querySelector<HTMLInputElement>('[name="day"]')?.validity?.badInput ?? false
  if (Object.values(problems.value).some(Boolean)) return toFirstError()
  unsure.value = null
  const { ok, value } = await form.run(send)
  if (!stillHere()) return
  if (!ok) return toFirstError()
  open.value = false
  emit('saved', value)
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="t(reminder ? 'cost_centers.reminder.form.edit_title' : 'cost_centers.reminder.form.add_title')" :description="showsDistance ? t('cost_centers.reminder.form.text') : undefined" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" :key="opened" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="reminder-form" @submit.prevent="save">
      <UiInput v-model="draft.title" name="title" required autocomplete="off" :maxlength="150" :label="t('cost_centers.reminder.form.title')" :hint="t(showsDistance ? 'cost_centers.reminder.form.title_hint_car' : 'cost_centers.reminder.form.title_hint')" :error="problem('title', 'title')" />
      <div class="grid items-start gap-4" :class="{ 'sm:grid-cols-2': showsDistance }">
        <div class="flex flex-col gap-4">
          <UiField v-slot="{ id: field, describedBy, invalid }" :label="t('cost_centers.reminder.form.day')" :required="!showsDistance" :error="problem('day', 'due_on')">
            <input
              :id="field"
              v-model="draft.day"
              type="date"
              name="day"
              :min="FIRST_DUE_DAY"
              :max="LAST_DUE_DAY"
              :aria-required="!showsDistance || undefined"
              :aria-describedby="describedBy"
              :aria-invalid="invalid || undefined"
              class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink"
              :class="invalid ? 'border-danger' : 'border-muted/70'"
            >
          </UiField>
          <UiSelect v-if="draft.day" v-model="draft.months" name="months" :label="t('cost_centers.reminder.form.again')" :options="months" :placeholder="t('cost_centers.reminder.form.once')" :error="form.fieldError('repeat_months')" />
        </div>
        <div v-if="showsDistance" class="flex flex-col gap-4">
          <UiInput v-model="draft.odometer" name="odometer" dir="ltr" inputmode="numeric" autocomplete="off" :maxlength="20" :label="t('cost_centers.reminder.form.odometer')" :error="problem('odometer', 'due_odometer')" />
          <UiInput v-if="draft.odometer.trim()" v-model="draft.distance" name="distance" dir="ltr" inputmode="numeric" autocomplete="off" :maxlength="20" :label="t('cost_centers.reminder.form.distance')" :hint="t('cost_centers.reminder.form.distance_hint')" :error="problem('distance', 'repeat_distance')" />
        </div>
      </div>
      <MoneyInput v-model="draft.amount" v-model:invalid="amountInvalid" :currency="currency" name="amount" :label="t('cost_centers.reminder.form.amount')" :hint="t('cost_centers.reminder.form.amount_hint')" :error="problem('amount', 'amount', 'amount.amount', 'amount.currency')" />
      <UiNotice v-if="unsure" kind="attention" data-testid="reminder-unsure">{{ t(unsure === 'new' ? 'cost_centers.reminder.form.unsure_new' : 'transactions.unsure.change') }}</UiNotice>
      <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton v-if="reminder?.can.delete" variant="secondary" size="sm" icon="trash" class="me-auto" :disabled="form.pending.value" data-testid="reminder-delete" @click="emit('remove')">{{ t('common.delete') }}</UiButton>
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="reminder-form-save">{{ t(reminder ? 'common.save' : 'cost_centers.reminder.form.add') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
