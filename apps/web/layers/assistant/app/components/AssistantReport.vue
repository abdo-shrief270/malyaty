<script setup lang="ts">
import type { AnswerReason } from '../types/assistant'

// Under what Claude wrote: tell us that it is offensive or wrong, without leaving the page. Claude's words go along, as nobody
// of us can read a chat, and the form says so first.
const props = defineProps<{ about: { message_id: string } | { month: string } }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const form = useFormSubmit()

const open = ref(false)
/** A long chat has many of these: the form is there once it is asked for. */
const wasOpened = ref(false)
const isSent = ref(false)
const reason = ref<AnswerReason>('offensive')
const note = ref('')
const reasons = computed(() => ANSWER_REASONS.map((value) => ({ value, label: t(`assistant.report.reasons.${value}`) })))
const failure = computed(() => (form.errorCode.value === 'rate_limited' ? t('assistant.report.too_many') : form.error.value))

watch(open, (value) => {
  if (value) wasOpened.value = true
  form.clear()
})
async function send(): Promise<void> {
  const { ok } = await form.run(() => api.post('/assistant/reports', { ...props.about, reason: reason.value, note: note.value.trim() || null }))
  if (!ok) return
  isSent.value = true
  open.value = false
}
</script>

<template>
  <p v-if="isSent" role="status" class="text-caption text-muted" data-testid="reported">{{ t('assistant.report.sent') }}</p>
  <div v-else>
    <button type="button" class="touch-area inline-flex items-center gap-1.5 text-caption text-muted hover:text-ink" data-testid="report" @click="open = true">
      <UiIcon name="flag" :size="14" />{{ t('assistant.report.open') }}
    </button>
    <UiDialog v-if="wasOpened" v-model:open="open" :title="t('assistant.report.title')">
      <form class="flex flex-col gap-4" novalidate data-testid="report-form" @submit.prevent="send">
        <FeedbackChoices v-model="reason" :label="t('assistant.report.reason')" :choices="reasons" />
        <FeedbackTextarea v-model="note" :label="t('assistant.report.note')" name="note" :maxlength="500" :error="form.fieldError('note')" />
        <p class="text-body text-muted">{{ t('assistant.report.along') }}</p>
        <UiNotice v-if="failure" kind="danger">{{ failure }}</UiNotice>
        <div class="flex flex-wrap gap-2">
          <UiButton type="submit" :loading="form.pending.value" data-testid="report-send">{{ t('assistant.report.send') }}</UiButton>
          <UiButton variant="secondary" :disabled="form.pending.value" @click="open = false">{{ t('assistant.not_now') }}</UiButton>
        </div>
      </form>
    </UiDialog>
  </div>
</template>
