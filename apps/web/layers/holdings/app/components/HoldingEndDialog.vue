<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Holding } from '../types/holdings'

// It was sold, came to its end or is gone: it is put away with its last day. What it brought is a transaction of its own.
//
//   reload    gets the newest version into `holding`: asked for when the change got no answer or was refused
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ holding: Holding; reload: () => Promise<void> }>()
const emit = defineEmits<{ saved: [holding: Holding] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const { today } = useExchangeRates()
const form = useFormSubmit()
const stillHere = useStillHere()
const id = useId()

const ended = ref('')
const filled = ref('')
const incomplete = ref(false)
const checked = ref(false)
watch(open, (isOpen) => {
  if (!isOpen) return
  ended.value = filled.value = props.holding.ended_on ?? today.value
  incomplete.value = checked.value = false
  form.clear()
})
watch(ended, () => (incomplete.value = false))

const problem = computed(() => {
  if (incomplete.value || !isEntryDay(ended.value)) return t('transactions.form.missing.day')
  if (ended.value > today.value) return t('worth.form.day_to_come')
  return props.holding.purchased_on && ended.value < props.holding.purchased_on ? t('worth.end.before') : null
})
const fieldError = computed(() => (checked.value ? problem.value : null) ?? form.fieldError('ended_on'))
const isDirty = computed(() => open.value && ended.value !== filled.value)
const guard = useUnsavedGuard(() => isDirty.value)
const element = useTemplateRef<HTMLFormElement>('element')
const dayField = useTemplateRef<{ read: () => boolean }>('dayField')
async function toField(): Promise<void> {
  await nextTick()
  element.value?.querySelector<HTMLElement>('input')?.focus()
}

async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  incomplete.value = dayField.value?.read() ?? false
  if (problem.value) return toField()
  const day = ended.value
  const { ok, value } = await form.run(async () => {
    try {
      return (await api.patch<ApiData<Holding>>(`/holdings/${props.holding.id}`, { is_archived: true, ended_on: day })).data
    } catch (cause) {
      if (isBehind(cause) && stillHere()) {
        await props.reload()
        await nextTick()
        // It was done after all.
        if (isAnswerLost(cause) && props.holding.ended_on === day) return props.holding
      }
      throw cause
    }
  })
  if (!stillHere()) return
  if (!ok) return toField()
  open.value = false
  emit('saved', value)
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="t('worth.end.title', { name: isolate(holding.name) })" :description="t('worth.end.text')" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="end-form" @submit.prevent="save">
      <WorthDayField ref="dayField" v-model="ended" :label="t('worth.end.day')" name="ended_on" :min="holding.purchased_on ?? undefined" :max="today" required :error="fieldError" />
      <UiNotice v-if="form.error.value && !fieldError" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="end-cancel" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="end-save">{{ t('worth.end.save') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
