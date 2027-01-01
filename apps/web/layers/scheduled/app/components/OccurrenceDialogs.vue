<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { OccurrenceActions } from '../composables/useOccurrenceActions'
import type { ScheduledOccurrence } from '../types/scheduled'

// The two questions about a day of something that repeats: how much it really was, and whether to leave it out this time.
const props = defineProps<{ actions: OccurrenceActions }>()

const { t, locale } = useI18n()
const api = useWorkspaceApi()
const form = useFormSubmit()
const stillHere = useStillHere()

const asked = computed(() => props.actions.asked.value)
/** Stays while the dialog closes. */
const occurrence = shallowRef<ScheduledOccurrence | null>(null)
watch(asked, (now) => {
  if (now) occurrence.value = now.occurrence
  form.clear()
})
const openOf = (what: 'confirm' | 'skip') => computed({ get: () => asked.value?.what === what, set: (isOpen: boolean) => !isOpen && props.actions.close() })
const confirmOpen = openOf('confirm')
const skipOpen = openOf('skip')

async function onRecorded(now: ScheduledOccurrence): Promise<void> {
  props.actions.close()
  // A rule of the workspace can keep it waiting.
  const isPosted = now.status === 'posted'
  await props.actions.changed(t(isPosted ? `scheduled.confirm.${now.direction}.done` : 'transactions.done.approval'), isPosted ? 'positive' : 'attention')
}
/** Somebody else decided first: the list says how. */
async function onBehind(message: string): Promise<void> {
  props.actions.close()
  await props.actions.changed(message, 'attention')
}

async function skip(): Promise<void> {
  const { id } = occurrence.value!
  let cause: unknown
  const { ok } = await form.run(() =>
    api.post<ApiData<ScheduledOccurrence>>(`/scheduled-occurrences/${id}/skip`).catch((failure: unknown) => {
      cause = failure
      throw failure
    }),
  )
  if (!stillHere()) return
  if (ok) {
    props.actions.close()
    return props.actions.changed(t('scheduled.skip.done'))
  }
  if (isApiError(cause) && [404, 409].includes(cause.status)) return onBehind(form.error.value!)
}
</script>

<template>
  <OccurrenceConfirmDialog v-if="occurrence" :key="occurrence.id" v-model:open="confirmOpen" :occurrence="occurrence" @recorded="onRecorded" @behind="onBehind" />
  <UiConfirmDialog
    v-model:open="skipOpen"
    :title="t('scheduled.skip.title', { title: isolate(occurrence?.item.title), date: formatDate(occurrence?.due_on, locale) })"
    :message="t(occurrence && isPlanKind(occurrence.item.kind) ? 'scheduled.skip.text_plan' : 'scheduled.skip.text')"
    :confirm-label="t('scheduled.skip.action')"
    :pending="form.pending.value"
    :error="form.error.value"
    @confirm="skip"
  />
</template>
