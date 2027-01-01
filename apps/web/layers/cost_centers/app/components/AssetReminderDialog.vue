<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { AssetReminder, CostCenter } from '../types/cost-centers'

// One thing to remember, and what to do about it: it was done, it has to wait, change it, or take it away. What somebody may do is
// in its `can`; anybody can look.
//
//   odometer   the last reading, which counts when none is typed
//   refresh    asks for the newest version: after a refusal, or when no answer came
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ reminder: AssetReminder; odometer: CostCenter['odometer']; refresh: () => Promise<void> }>()
const emit = defineEmits<{ done: [now: AssetReminder]; snoozed: []; change: []; remove: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { today } = useExchangeRates()
const form = useFormSubmit()
const stillHere = useStillHere()
const { money, day, km, number, dueText, leftText, isMarked, repeatText, odometerProblem } = useAssetText()
const id = useId()

type Step = 'view' | 'done' | 'later'
const step = ref<Step>('view')
const fieldsOf = () => ({ doneOn: today.value, odometer: '', until: addDays(today.value, 7) })
const draft = reactive(fieldsOf())
const filled = shallowRef(fieldsOf())
const dayIncomplete = ref(false)
const checked = ref(false)
const misfit = ref<string | null>(null)
const isUnsure = ref(false)
function go(to: Step): void {
  filled.value = fieldsOf()
  Object.assign(draft, filled.value)
  dayIncomplete.value = checked.value = isUnsure.value = false
  misfit.value = null
  form.clear()
  step.value = to
}
watch(open, (isOpen) => isOpen && go('view'), { immediate: true })
watch([() => draft.doneOn, () => draft.odometer, () => draft.until], () => {
  misfit.value = null
  dayIncomplete.value = false
})

const element = useTemplateRef<HTMLElement>('element')
/** The button that led here is gone. */
watch(step, async (now) => {
  if (!open.value) return
  await nextTick()
  const first = now === 'view' ? document.querySelector<HTMLElement>('dialog[open] [data-testid="reminder-done"]') : element.value?.querySelector<HTMLElement>('input')
  first?.focus()
})

const facts = computed(() => {
  const { reminder } = props
  const left = leftText(reminder)
  return [
    { name: 'when', text: dueText(reminder) },
    ...(left ? [{ name: 'left', text: left, marked: isMarked(reminder) }] : []),
    ...(repeatText(reminder) ? [{ name: 'repeats', text: repeatText(reminder) }] : []),
    ...(reminder.amount ? [{ name: 'amount', text: money(reminder.amount) }] : []),
    ...(reminder.last_done_on ? [{ name: 'last', text: [day(reminder.last_done_on), reminder.last_done_odometer !== null && km(reminder.last_done_odometer)].filter(Boolean).join(' · ') }] : []),
  ] as { name: string; text: string; marked?: boolean }[]
})
const isOver = computed(() => props.reminder.state === 'done')
const asksOdometer = computed(() => props.reminder.due_odometer !== null)
/** What counts when none is typed: it never goes back behind the last time. */
const usual = computed(() => (props.odometer || props.reminder.last_done_odometer !== null ? Math.max(props.odometer?.value ?? 0, props.reminder.last_done_odometer ?? 0) : null))

const reading = computed(() => (draft.odometer.trim() ? readWholeNumber(draft.odometer, 0, MAX_ODOMETER) : null))
const problems = computed(() => {
  const on = step.value === 'done' ? draft.doneOn : draft.until
  const isDay = !dayIncomplete.value && isEntryDay(on)
  return {
    day: !isDay ? t('transactions.form.missing.day') : step.value === 'done' && on > today.value ? t('cost_centers.log.missing.day_to_come') : step.value === 'later' && on <= today.value ? t('cost_centers.reminder.later.after_today') : null,
    odometer: step.value !== 'done' ? null : draft.odometer.trim() ? (reading.value === null ? t('cost_centers.log.missing.odometer') : null) : props.reminder.repeat_distance && usual.value === null ? t('cost_centers.reminder.done.needs_odometer') : null,
  }
})
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !/^(done_on|odometer|until)$/.test(name) || (name === 'odometer' && !asksOdometer.value))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})

const isDirty = computed(() => open.value && step.value !== 'view' && Object.keys(changedFields({ ...draft }, filled.value)).length > 0)
const guard = useUnsavedGuard(() => isDirty.value)

async function save(): Promise<void> {
  if (form.pending.value || step.value === 'view') return
  const what = step.value
  checked.value = true
  isUnsure.value = false
  dayIncomplete.value = element.value?.querySelector<HTMLInputElement>('[name="day"]')?.validity?.badInput ?? false
  if (!Object.values(problems.value).some(Boolean)) {
    const path = `/cost-centers/${props.reminder.cost_center.id}/reminders/${props.reminder.id}`
    const typed = reading.value
    // Both can be sent again after a lost answer: nothing happens twice.
    const { ok, value } = await form.run(async () => {
      try {
        return (await (what === 'done' ? api.post<ApiData<AssetReminder>>(`${path}/done`, { done_on: draft.doneOn, ...(typed === null ? {} : { odometer: typed }) }) : api.post<ApiData<AssetReminder>>(`${path}/snooze`, { until: draft.until }))).data
      } catch (cause) {
        misfit.value = odometerProblem(cause, typed)
        isUnsure.value = isAnswerLost(cause)
        if (isBehind(cause) && stillHere()) void props.refresh()
        throw cause
      }
    })
    if (!stillHere()) return
    if (ok) {
      open.value = false
      return what === 'done' ? emit('done', value) : emit('snoozed')
    }
  }
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('input'))?.focus()
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="reminder.title" :description="step === 'view' ? reminder.cost_center.name : t(`cost_centers.reminder.${step}.text`)" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <dl v-if="step === 'view'" class="divide-y divide-line" data-testid="reminder-facts">
      <div v-for="fact in facts" :key="fact.name" class="flex flex-wrap items-baseline justify-between gap-x-4 py-2.5">
        <dt class="text-body text-muted">{{ t(`cost_centers.reminder.facts.${fact.name}`) }}</dt>
        <dd class="text-body" :class="fact.marked ? 'font-semibold text-attention' : 'text-ink'">{{ fact.text }}</dd>
      </div>
      <div v-if="reminder.scheduled_item" class="flex flex-wrap items-baseline justify-between gap-x-4 py-2.5">
        <dt class="text-body text-muted">{{ t('cost_centers.reminder.facts.paid_by') }}</dt>
        <dd class="text-body text-ink">
          <NuxtLink v-if="can('scheduled.view')" :to="localePath(`/app/scheduled/${reminder.scheduled_item.id}`)" class="touch-area font-semibold text-primary hover:text-primary-strong"><bdi>{{ reminder.scheduled_item.title }}</bdi></NuxtLink>
          <bdi v-else>{{ reminder.scheduled_item.title }}</bdi>
        </dd>
      </div>
    </dl>
    <form v-else :id="id" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="reminder-act-form" @submit.prevent="save">
      <UiField v-slot="{ id: field, describedBy, invalid }" :label="t(`cost_centers.reminder.${step}.day`)" required :error="problem('day', 'done_on', 'until')">
        <input
          :id="field"
          :value="step === 'done' ? draft.doneOn : draft.until"
          type="date"
          name="day"
          :min="step === 'done' ? (reminder.last_done_on ?? FIRST_ENTRY_DAY) : addDays(today, 1)"
          :max="step === 'done' ? today : LAST_ENTRY_DAY"
          aria-required="true"
          :aria-describedby="describedBy"
          :aria-invalid="invalid || undefined"
          class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink"
          :class="invalid ? 'border-danger' : 'border-muted/70'"
          @input="draft[step === 'done' ? 'doneOn' : 'until'] = ($event.target as HTMLInputElement).value"
        >
      </UiField>
      <UiInput v-if="step === 'done' && asksOdometer" v-model="draft.odometer" name="odometer" inputmode="numeric" autocomplete="off" :maxlength="20" :label="t('cost_centers.log.odometer')" :placeholder="usual === null ? undefined : number(usual)" :hint="usual === null ? undefined : t('cost_centers.reminder.done.odometer_hint', { distance: km(usual) })" :error="misfit ?? problem('odometer', 'odometer')" />
      <UiNotice v-if="isUnsure" kind="attention" data-testid="reminder-unsure">{{ t('cost_centers.reminder.unsure') }}</UiNotice>
      <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <template v-if="step === 'view'">
        <UiButton variant="secondary" size="sm" class="me-auto" data-testid="reminder-close" @click="close">{{ t('cost_centers.close') }}</UiButton>
        <!-- Who may change it deletes it there. -->
        <UiButton v-if="reminder.can.delete && !reminder.can.update" variant="secondary" size="sm" icon="trash" data-testid="reminder-delete" @click="emit('remove')">{{ t('common.delete') }}</UiButton>
        <UiButton v-if="reminder.can.update" variant="secondary" size="sm" icon="pencil" data-testid="reminder-change" @click="emit('change')">{{ t('common.edit') }}</UiButton>
        <UiButton v-if="reminder.can.complete && !isOver" variant="secondary" size="sm" data-testid="reminder-later" @click="go('later')">{{ t('cost_centers.reminder.later.action') }}</UiButton>
        <UiButton v-if="reminder.can.complete && !isOver" size="sm" icon="check" data-testid="reminder-done" @click="go('done')">{{ t('cost_centers.reminder.done.action') }}</UiButton>
      </template>
      <template v-else>
        <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="reminder-back" @click="guard.attempt(() => go('view'))">{{ t('common.back') }}</UiButton>
        <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="reminder-save">{{ t(`cost_centers.reminder.${step}.save`) }}</UiButton>
      </template>
    </template>
  </GuardedDialog>
</template>
