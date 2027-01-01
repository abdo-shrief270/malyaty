<script setup lang="ts">
import type { FeedbackItem, FeedbackKind } from '../types/feedback'
import type { ApiData } from '~/types/api'

// Where somebody writes to us. It says what goes along with the words: the workspace and the page they came from.
const emit = defineEmits<{ sent: [item: FeedbackItem]; lost: [] }>()

const { t } = useI18n()
const api = useApi()
const session = useSession()
const workspaces = useWorkspaces()
const origin = useFeedbackOrigin()
const toasts = useToasts()
const form = useFormSubmit()

const kind = ref<FeedbackKind>('idea')
const title = ref('')
const body = ref('')
const checked = ref(false)
const isLost = ref(false)
const guard = useUnsavedGuard(() => !!title.value.trim() || !!body.value.trim())

const kinds = computed(() => FEEDBACK_KINDS.map((value) => ({ value, label: t(`feedback.kinds.${value}`) })))
const isShort = computed(() => [...title.value.trim()].length < FEEDBACK_TITLE.min)
const titleError = computed(() => (checked.value && isShort.value ? t('feedback.form.title_short') : form.fieldError('title')))
const failure = computed(() => {
  if (isLost.value) return t('feedback.form.lost')
  return form.errorCode.value === 'rate_limited' ? t('feedback.form.too_many') : form.error.value
})
const along = computed(() => {
  const workspace = workspaces.current.value?.name
  if (workspace && origin.value) return 'both'
  return workspace ? 'workspace' : origin.value ? 'page' : 'nothing'
})

const element = useTemplateRef<HTMLFormElement>('element')
async function send(): Promise<void> {
  checked.value = true
  isLost.value = false
  if (isShort.value) {
    form.clear()
    await nextTick()
    element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
    return
  }
  const typed = { title: title.value, body: body.value }
  const { ok, value } = await form.run(async () => {
    try {
      const sent = { kind: kind.value, title: title.value.trim(), body: body.value.trim() || null, page: origin.value, workspace_id: workspaces.currentId.value }
      return (await api.post<ApiData<FeedbackItem>>('/feedback', sent)).data
    } catch (cause) {
      isLost.value = isAnswerLost(cause)
      throw cause
    }
  })
  // It may be there all the same: the list tells.
  if (isLost.value) emit('lost')
  if (!ok) return
  // What was typed meanwhile stays.
  if (title.value === typed.title) title.value = ''
  if (body.value === typed.body) body.value = ''
  checked.value = false
  // Our answer is mailed to a confirmed address only.
  toasts.success(t(session.user.value?.email_verified ? 'feedback.form.sent' : 'feedback.form.sent_unconfirmed'))
  emit('sent', value)
}
</script>

<template>
  <UiCard :title="t('feedback.title')" :description="t('feedback.text')">
    <form ref="element" class="flex flex-col gap-4" novalidate data-testid="feedback-form" @submit.prevent="send">
      <FeedbackChoices v-model="kind" :label="t('feedback.form.kind')" :choices="kinds" />
      <UiInput v-model="title" :label="t('feedback.form.title')" name="title" :dir="title ? 'auto' : undefined" :maxlength="FEEDBACK_TITLE.max" required :error="titleError" />
      <FeedbackTextarea v-model="body" :label="t('feedback.form.body')" name="body" :maxlength="FEEDBACK_TEXT_MAX" :error="form.fieldError('body')" />
      <div class="flex flex-col gap-1 text-caption text-muted">
        <p>{{ t(kind === 'idea' ? 'feedback.form.idea_note' : 'feedback.form.note') }}</p>
        <p v-if="along !== 'nothing'" data-testid="goes-along">
          <i18n-t :keypath="`feedback.form.along.${along}`" scope="global">
            <template #workspace><bdi>{{ workspaces.current.value?.name }}</bdi></template>
            <template #page><span class="ltr-run break-all">{{ origin }}</span></template>
          </i18n-t>
        </p>
      </div>
      <UiNotice v-if="failure" kind="danger" data-testid="form-error">{{ failure }}</UiNotice>
      <UiButton type="submit" icon="send" class="max-sm:w-full sm:self-start" :loading="form.pending.value" data-testid="send">{{ t('feedback.form.send') }}</UiButton>
    </form>
    <UnsavedQuestion :guard="guard" />
  </UiCard>
</template>
