<script setup lang="ts">
import type { AdminFeedbackDetail, FeedbackStatus } from '../../../types/feedback'
import type { ApiData } from '~/types/api'

// One message (GET /admin/feedback/{id}): what it says, who sent it, and what we do with it. What the person wrote is shown as
// text. The answer and the note are typed here, so nothing else that changes may take them away.
const { t } = useI18n()
const route = useRoute()
const localePath = useLocalePath()
const api = useAdminApi()
const labels = useAdminLabels()
const toasts = useToasts()

const path = `/feedback/${encodeURIComponent(String(route.params.id))}`
const record = useRecord(async () => (await api.get<ApiData<AdminFeedbackDetail>>(path)).data)
const item = computed(() => record.data.value)
const heading = computed(() => isolate(item.value?.title))

useHead({ title: () => item.value?.title ?? t('feedback.admin.title') })

// --- what is typed --------------------------------------------------------------------------------------------------
const { text: answer, isDirty: answerDirty, sent: answerSent } = useKeptField(() => item.value?.answer ?? '')
const { text: note, isDirty: noteDirty, sent: noteSent } = useKeptField(() => item.value?.admin_note ?? '')
const guard = useUnsavedGuard(() => !!item.value && (answerDirty.value || noteDirty.value))

// The number in the navigation counts the new ones that were never answered.
const inNavigation = useFeedbackSummary()
watch(() => item.value && `${item.value.status} ${item.value.answered_at}`, (now, before) => before && now && void inNavigation.refresh())

// --- changes ----------------------------------------------------------------------------------------------------------
type Part = 'status' | 'public' | 'note' | 'answer'
const actions = { status: useAdminAction(), public: useAdminAction(), note: useAdminAction(), answer: useAdminAction() }
const lost = ref<Part | null>(null)
const busy = computed(() => Object.values(actions).some((action) => action.pending.value))
const errorOf = (part: Part): string | null => (lost.value === part ? t(`feedback.admin.lost.${part === 'answer' ? 'answer' : 'change'}`) : actions[part].error.value)

/** Sends a change; `apply` puts its answer on the page. When the answer got lost, what is there now is asked for. */
async function change<T extends ApiData<AdminFeedbackDetail>>(part: Part, about: string, request: () => Promise<T>, apply: (set: () => void) => Promise<void> | void = (set) => set()): Promise<T | null> {
  if (busy.value) return null
  lost.value = null
  const { ok, value } = await actions[part].run(async () => {
    try {
      return await request()
    } catch (cause) {
      if (isAnswerLost(cause)) lost.value = part
      throw cause
    }
  }, about)
  if (ok) await apply(() => record.set(value.data))
  else if (lost.value) await record.refresh()
  return ok ? value : null
}
const patch = (part: Part, about: string, body: Partial<Pick<AdminFeedbackDetail, 'status' | 'is_public' | 'admin_note'>>, apply?: (set: () => void) => Promise<void>) => change(part, about, () => api.patch<ApiData<AdminFeedbackDetail>>(path, body), apply)

async function setStatus(status: FeedbackStatus): Promise<void> {
  if (status === item.value?.status) return
  if (await patch('status', t('feedback.admin.status_about', { title: heading.value }), { status })) toasts.success(t('common.saved'))
}
async function setPublic(isPublic: boolean): Promise<void> {
  const saved = await patch('public', t(isPublic ? 'feedback.admin.public.about_on' : 'feedback.admin.public.about_off', { title: heading.value }), { is_public: isPublic })
  if (saved) toasts.success(t(isPublic ? 'feedback.admin.public.on' : 'feedback.admin.public.off'))
}
async function saveNote(): Promise<void> {
  const typed = note.value
  if (await patch('note', t('feedback.admin.note.about', { title: heading.value }), { admin_note: typed.trim() || null }, (set) => noteSent(typed, set))) toasts.success(t('common.saved'))
}

const answerMissing = ref(false)
/** The answer is kept, and nobody was written to. Not while it is sent again: what becomes of that is said anew. */
const notEmailed = computed(() => item.value?.answer_emailed === false && !actions.answer.pending.value)
/** Each answer is mailed, so the one that is there already is not sent again, unless it was not mailed. */
const isAnswered = computed(() => !!item.value?.answer && !answerDirty.value && item.value.answer_emailed !== false)
async function sendAnswer(): Promise<void> {
  if (isAnswered.value) return
  const typed = answer.value
  const text = typed.trim()
  answerMissing.value = !text
  if (!text) return
  const saved = await change('answer', t('feedback.admin.answer.about', { title: heading.value }), () => api.post<ApiData<AdminFeedbackDetail> & { meta: { emailed: boolean } }>(`${path}/answer`, { answer: text }), (set) => answerSent(typed, set))
  if (!saved) return
  if (saved.meta.emailed) toasts.success(t('feedback.admin.answer.sent'))
  // The button rests now.
  await keepFocus('[data-testid="answer-form"]')
}

const statuses = computed(() => FEEDBACK_STATUSES.map((value) => ({ value, label: t(`feedback.admin.status.${value}`) })))
const facts = 'flex items-start justify-between gap-4 py-2.5'
</script>

<template>
  <div>
    <AdminBackLink :to="localePath('/admin/feedback')" :label="t('feedback.admin.title')" />
    <UiAsync :pending="record.pending.value" skeleton="card">
      <AdminMissing v-if="record.error.value || !item" :error="record.error.value" :message="t('feedback.admin.missing')" :to="localePath('/admin/feedback')" :label="t('feedback.admin.title')" @retry="record.load()" />
      <div v-else class="flex flex-col gap-[22px]">
        <UiPageHeader :title="item.title" class="!mb-0" />
        <UiNotice v-if="record.stale.value" kind="attention" data-testid="stale">
          {{ t('feedback.admin.stale') }}
          <template #action><UiButton variant="secondary" size="sm" @click="record.refresh()">{{ t('states.retry') }}</UiButton></template>
        </UiNotice>

        <div class="grid items-start gap-[22px] xl:grid-cols-[3fr_2fr]">
          <div class="flex min-w-0 flex-col gap-[22px]">
            <UiCard :title="t('feedback.admin.message')">
              <p class="mb-1 text-caption text-muted">{{ t(`feedback.admin.kinds.${item.kind}`) }}</p>
              <p v-if="item.body" class="text-body break-words whitespace-pre-wrap text-ink" dir="auto" data-testid="message-body">{{ item.body }}</p>
              <p v-else class="text-body text-muted">{{ t('feedback.admin.no_body') }}</p>
              <p v-if="item.kind === 'idea'" class="mt-3 flex flex-wrap items-center gap-2.5">
                <FeedbackVotes :votes="item.votes" />
                <span class="text-caption text-muted" aria-hidden="true">{{ t('feedback.admin.want') }}</span>
              </p>
            </UiCard>

            <UiCard :title="t('feedback.admin.answer.title')">
              <p v-if="!item.user" class="text-body text-muted" data-testid="nobody-to-answer">{{ t('feedback.admin.answer.nobody') }}</p>
              <form v-else tabindex="-1" class="flex flex-col items-start gap-3.5 outline-none" novalidate data-testid="answer-form" @submit.prevent="sendAnswer">
                <FeedbackTextarea v-model="answer" class="w-full" name="answer" :rows="4" :label="t(`feedback.admin.answer.${item.answer_emailed === false ? 'label_unsent' : 'label'}`)" :hint="item.answered_at ? t(`feedback.admin.answer.${item.answer_emailed === false ? 'again_unsent' : 'again'}`, { when: labels.when(item.answered_at) }) : undefined" :error="answerMissing && !answer.trim() ? t('admin.required') : actions.answer.fieldError('answer')" />
                <UiNotice v-if="errorOf('answer')" kind="danger" class="w-full bg-ground!" data-testid="answer-error">{{ errorOf('answer') }}</UiNotice>
                <UiNotice v-if="notEmailed" kind="attention" class="w-full bg-ground!" data-testid="not-emailed">{{ t('feedback.admin.answer.not_emailed') }}</UiNotice>
                <UiButton type="submit" icon="send" :loading="actions.answer.pending.value" :disabled="busy || isAnswered" data-testid="send-answer">{{ t('feedback.admin.answer.send') }}</UiButton>
              </form>
            </UiCard>
          </div>

          <div class="flex min-w-0 flex-col gap-[22px]">
            <UiCard :title="t('feedback.admin.status_label')" class="flex flex-col">
              <FeedbackChoices :model-value="item.status" :label="t('feedback.admin.status_label')" :choices="statuses" :disabled="busy" @update:model-value="setStatus" />
              <p class="mt-3 text-caption text-muted">{{ t(item.is_public ? 'feedback.admin.status_voters' : 'feedback.admin.status_sender') }}</p>
              <UiNotice v-if="errorOf('status')" kind="danger" class="mt-3 bg-ground!" data-testid="status-error">{{ errorOf('status') }}</UiNotice>
              <div v-if="item.kind === 'idea'" class="mt-3 border-t border-line pt-3">
                <div class="flex items-center justify-between gap-4">
                  <p class="text-row text-ink" aria-hidden="true">{{ t('feedback.admin.public.label') }}</p>
                  <UiSwitch :model-value="item.is_public" :label="t('feedback.admin.public.label')" hide-label :loading="actions.public.pending.value" :disabled="busy && !actions.public.pending.value" data-testid="public" @toggle="setPublic" />
                </div>
                <p class="text-caption text-muted">{{ t('feedback.admin.public.text') }}</p>
                <UiNotice v-if="errorOf('public')" kind="danger" class="mt-3 bg-ground!" data-testid="public-error">{{ errorOf('public') }}</UiNotice>
              </div>
            </UiCard>

            <UiCard :title="t('feedback.admin.from')">
              <dl class="divide-y divide-line text-body" data-testid="sender">
                <div :class="facts">
                  <dt class="shrink-0 text-muted">{{ t('feedback.admin.name') }}</dt>
                  <dd class="min-w-0 text-end"><AdminPerson v-if="item.user" :user="item.user" class="items-end" /><template v-else>{{ t('feedback.admin.nobody') }}</template></dd>
                </div>
                <div :class="facts">
                  <dt class="shrink-0 text-muted">{{ t('feedback.admin.workspace') }}</dt>
                  <dd class="min-w-0 text-end">
                    <NuxtLink v-if="item.workspace" :to="localePath(`/admin/workspaces/${item.workspace.id}`)" class="font-semibold break-words text-primary hover:text-primary-strong hover:underline"><bdi>{{ item.workspace.name }}</bdi></NuxtLink>
                    <template v-else>{{ t('admin.not_given') }}</template>
                  </dd>
                </div>
                <div :class="facts">
                  <dt class="shrink-0 text-muted">{{ t('feedback.admin.sent_from') }}</dt>
                  <dd class="min-w-0 text-end text-ink"><template v-if="item.page"><span class="ltr-run break-all">{{ item.page }}</span> · </template>{{ t(`devices.platforms.${item.platform}`) }}</dd>
                </div>
                <div :class="facts">
                  <dt class="shrink-0 text-muted">{{ t('feedback.admin.language') }}</dt>
                  <dd class="text-end text-ink">{{ labels.language(item.locale) }}</dd>
                </div>
                <div :class="facts">
                  <dt class="shrink-0 text-muted">{{ t('feedback.admin.sent_at') }}</dt>
                  <dd class="text-end text-ink">{{ labels.when(item.created_at) }}</dd>
                </div>
              </dl>
            </UiCard>

            <UiCard :title="t('feedback.admin.note.title')">
              <form class="flex flex-col items-start gap-3.5" novalidate data-testid="note-form" @submit.prevent="saveNote">
                <FeedbackTextarea v-model="note" class="w-full" name="note" :rows="3" :label="t('feedback.admin.note.label')" :error="actions.note.fieldError('admin_note')" />
                <UiNotice v-if="errorOf('note')" kind="danger" class="w-full bg-ground!" data-testid="note-error">{{ errorOf('note') }}</UiNotice>
                <UiButton type="submit" variant="secondary" :loading="actions.note.pending.value" :disabled="busy" data-testid="save-note">{{ t('feedback.admin.note.save') }}</UiButton>
              </form>
            </UiCard>
          </div>
        </div>
      </div>
    </UiAsync>
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
