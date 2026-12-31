<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Project } from '#layers/projects/app/types/projects'
import type { TimeEntry } from '../types/time'
import type { TimeDraft } from '../utils/time'

// Notes time the person worked. The project and the day stay for the next one.
//
//   project   what the page is about, when it is about one
//   added     something was added, or may have been: the lists on screen are behind
const props = withDefaults(defineProps<{ project?: Project | null }>(), { project: null })
const emit = defineEmits<{ added: [] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const { today } = useExchangeRates()
const toasts = useToasts()
const stillHere = useStillHere()
const form = useFormSubmit()
const element = useTemplateRef<HTMLFormElement>('element')

const draft = reactive<TimeDraft>({ project: null, day: today.value, hours: '', minutes: '', note: '', billable: true })
const { problemOf, otherError, check, clear, toFirstError, follow } = useTimeForm(draft, form, element)
let filledDay = draft.day
// Which day it is in the workspace is the API's to say, and it can take a moment.
watch(today, (now) => {
  if (draft.day === filledDay) draft.day = now
  filledDay = now
})
watch(
  () => props.project,
  (now, before) => {
    if (!now || (draft.project && draft.project.id !== before?.id)) return
    draft.project = { id: now.id, name: now.name }
    follow(now)
  },
  { immediate: true },
)

const isDirty = computed(() => !!(draft.hours.trim() || draft.minutes.trim() || draft.note.trim()))
const guard = useUnsavedGuard(() => isDirty.value)
/** No answer came back: it may be there. */
const isUnsure = ref(false)

async function save(): Promise<void> {
  if (form.pending.value || !check()) return
  isUnsure.value = false
  const { ok } = await form.run(async () => {
    try {
      return (await api.post<ApiData<TimeEntry>>('/time-entries', timeInput(draft))).data
    } catch (cause) {
      isUnsure.value = isAnswerLost(cause)
      throw cause
    }
  })
  if (!stillHere()) return
  if (ok) {
    Object.assign(draft, { hours: '', minutes: '', note: '' })
    clear()
    toasts.success(t('time.added'))
  }
  if (ok || isUnsure.value) emit('added')
  if (!ok) return toFirstError()
  await nextTick()
  if (isFocusLost()) element.value?.querySelector<HTMLElement>('[name="hours"]')?.focus()
}
</script>

<template>
  <UiCard :title="t('time.form.title')">
    <form ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="time-form" @submit.prevent="save">
      <TimeFields v-model:draft="draft" :problem-of="problemOf" @choose="follow" />
      <UiNotice v-if="isUnsure" kind="attention" data-testid="time-unsure">{{ t('time.unsure.new') }}</UiNotice>
      <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <UiSwitch v-model="draft.billable" :label="t('time.form.billable')" data-testid="time-billable" />
        <UiButton type="submit" icon="plus" :loading="form.pending.value" data-testid="time-save">{{ t('time.form.add') }}</UiButton>
      </div>
    </form>
    <UnsavedQuestion :guard="guard" />
  </UiCard>
</template>
