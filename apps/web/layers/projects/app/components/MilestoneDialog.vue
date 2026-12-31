<script setup lang="ts">
import type { ApiData, Money } from '~/types/api'
import type { Milestone, MilestoneInput } from '../types/projects'

// Adds a stage to a project, or changes one (`milestone`).
//
//   reload   gets the newest version into `milestone`: asked for when a change got no answer or was refused
const open = defineModel<boolean>('open', { default: false })
const props = withDefaults(defineProps<{ projectId: string; currency: string; milestone?: Milestone | null; reload?: () => Promise<void> }>(), { milestone: null, reload: undefined })
const emit = defineEmits<{ saved: [milestone: Milestone]; remove: []; behind: [] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const form = useFormSubmit()
const stillHere = useStillHere()
const id = useId()

const fieldsOf = (milestone: Milestone | null) => ({ title: milestone?.title ?? '', amount: milestone?.amount.amount ?? (null as number | null), day: milestone?.due_on ?? '' })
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
    filled.value = fieldsOf(props.milestone)
    Object.assign(draft, filled.value)
    amountInvalid.value = dayIncomplete.value = checked.value = false
    unsure.value = null
    form.clear()
    opened.value += 1
  },
  { immediate: true },
)
watch(
  () => props.milestone,
  (milestone) => {
    if (!milestone || !open.value) return
    const now = fieldsOf(milestone)
    followRecord(draft, filled.value, now)
    filled.value = now
  },
)
watch(() => draft.day, () => (dayIncomplete.value = false))

const problems = computed(() => ({
  title: draft.title.trim() ? null : t('projects.stage.missing.title'),
  amount: amountInvalid.value ? t('currency.money.number') : draft.amount === null ? t('transactions.form.missing.amount') : draft.amount <= 0 ? t('transactions.form.missing.zero') : draft.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null,
  day: dayIncomplete.value || (draft.day && !isDueDay(draft.day)) ? t('transactions.form.missing.day') : null,
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !/^(title|amount(\..+)?|due_on)$/.test(name))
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

const input = (): MilestoneInput => ({ title: draft.title.trim(), amount: { amount: draft.amount!, currency: props.currency } satisfies Money, due_on: draft.day || null })
const changes = (milestone: Milestone): Partial<MilestoneInput> => changedFields(input(), { title: milestone.title, amount: milestone.amount, due_on: milestone.due_on })

async function send(): Promise<Milestone> {
  const { milestone } = props
  const path = `/projects/${props.projectId}/milestones`
  if (milestone && !Object.keys(changes(milestone)).length) return milestone
  try {
    return (await (milestone ? api.patch<ApiData<Milestone>>(`${path}/${milestone.id}`, changes(milestone)) : api.post<ApiData<Milestone>>(path, input()))).data
  } catch (cause) {
    if (isBehind(cause) && stillHere()) {
      emit('behind')
      await props.reload?.()
      await nextTick()
      if (milestone && isAnswerLost(cause) && props.milestone && !Object.keys(changes(props.milestone)).length) return props.milestone
    }
    if (isAnswerLost(cause)) unsure.value = milestone ? 'change' : 'new'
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
  <GuardedDialog v-model:open="open" :title="t(milestone ? 'projects.stage.edit_title' : 'projects.stage.add_title')" :description="milestone ? undefined : t('projects.stage.text')" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" :key="opened" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="stage-form" @submit.prevent="save">
      <UiInput v-model="draft.title" :label="t('projects.stage.title')" :hint="t('projects.stage.title_hint')" name="title" required autocomplete="off" :maxlength="150" :error="problem('title', 'title')" />
      <MoneyInput v-model="draft.amount" v-model:invalid="amountInvalid" :currency="currency" :label="t('projects.stage.amount')" name="amount" required :error="problem('amount', 'amount', 'amount.amount', 'amount.currency')" />
      <UiField v-slot="{ id: field, describedBy, invalid }" :label="t(milestone?.status === 'due' ? 'projects.stage.day_due' : 'projects.stage.day')" :error="problem('day', 'due_on')">
        <input
          :id="field"
          v-model="draft.day"
          type="date"
          name="day"
          :min="FIRST_DUE_DAY"
          :max="LAST_DUE_DAY"
          :aria-describedby="describedBy"
          :aria-invalid="invalid || undefined"
          class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink"
          :class="invalid ? 'border-danger' : 'border-muted/70'"
        >
      </UiField>
      <UiNotice v-if="unsure" kind="attention" data-testid="stage-unsure">{{ t(`projects.stage.unsure_${unsure}`) }}</UiNotice>
      <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton v-if="milestone?.can.delete" variant="secondary" size="sm" icon="trash" class="me-auto" :disabled="form.pending.value" data-testid="stage-delete" @click="emit('remove')">{{ t('common.delete') }}</UiButton>
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="stage-save">{{ milestone ? t('common.save') : t('projects.stage.add') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
