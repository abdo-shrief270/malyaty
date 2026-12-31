<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { TimeEntry } from '../types/time'
import type { TimeDraft } from '../utils/time'

// Changes one entry, or leads to deleting it. Only what is different is sent.
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ entry: TimeEntry }>()
/** `behind`: somebody else changed or deleted it, or it went on an invoice, and this says why it was refused. */
const emit = defineEmits<{ saved: []; remove: []; behind: [message: string] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const form = useFormSubmit()
const stillHere = useStillHere()
const id = useId()
const element = useTemplateRef<HTMLFormElement>('element')

const draft = reactive<TimeDraft>(timeDraftOf(props.entry))
const { problemOf, otherError, check, clear, toFirstError } = useTimeForm(draft, form, element)
const filled = shallowRef<TimeDraft>(timeDraftOf(props.entry))
const isUnsure = ref(false)
watch(open, (isOpen) => {
  if (!isOpen) return
  filled.value = timeDraftOf(props.entry)
  Object.assign(draft, timeDraftOf(props.entry))
  isUnsure.value = false
  clear()
})
const isDirty = computed(() => open.value && Object.keys(changedFields({ ...draft }, filled.value)).length > 0)
const guard = useUnsavedGuard(() => isDirty.value)

async function save(): Promise<void> {
  if (form.pending.value || !check()) return
  isUnsure.value = false
  const changes = changedFields(timeInput(draft), timeInput(filled.value))
  const { ok } = await form.run(async () => {
    if (!Object.keys(changes).length) return
    try {
      await api.patch<ApiData<TimeEntry>>(`/time-entries/${props.entry.id}`, changes)
    } catch (cause) {
      isUnsure.value = isAnswerLost(cause)
      throw cause
    }
  })
  if (!stillHere()) return
  if (!ok) {
    if (['time_entry_invoiced', 'not_found', 'forbidden'].includes(form.errorCode.value ?? '')) {
      const message = form.error.value!
      open.value = false
      return emit('behind', message)
    }
    return toFirstError()
  }
  open.value = false
  emit('saved')
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="t('time.form.edit_title')" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="time-edit-form" @submit.prevent="save">
      <TimeFields v-model:draft="draft" :problem-of="problemOf" narrow />
      <UiSwitch v-model="draft.billable" :label="t('time.form.billable')" />
      <UiNotice v-if="isUnsure" kind="attention" data-testid="time-unsure">{{ t('transactions.unsure.change') }}</UiNotice>
      <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton v-if="entry.can.delete" variant="secondary" size="sm" icon="trash" class="me-auto" :disabled="form.pending.value" data-testid="time-delete" @click="emit('remove')">{{ t('common.delete') }}</UiButton>
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="time-cancel" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="time-change">{{ t('common.save') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
