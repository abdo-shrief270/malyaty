<script setup lang="ts">
import type { FeedbackItem } from '../types/feedback'
import type { ApiPage } from '~/types/api'

// What the person sent, newest first: what became of it, our answer, and taking it back.
defineProps<{ readonly?: boolean }>()
// `deleted`: one that others saw.
const emit = defineEmits<{ deleted: [] }>()

const { t, locale } = useI18n()
const api = useApi()
const toasts = useToasts()
const form = useFormSubmit()

const list = useCursorList<FeedbackItem>((cursor) => api.get<ApiPage<FeedbackItem>>('/feedback', { query: { scope: 'mine', cursor, limit: 10 } }))

const target = ref<FeedbackItem | null>(null)
const asking = ref(false)
function ask(item: FeedbackItem): void {
  form.clear()
  target.value = item
  asking.value = true
}
async function remove(): Promise<void> {
  const item = target.value
  if (!item) return
  const giveBack = rowPlace('data-feedback-id', item.id, '[data-testid="mine"]')
  let isLost = false
  const { ok } = await form.run(async () => {
    try {
      await api.delete(`/feedback/${item.id}`)
    } catch (cause) {
      // Gone already, from another tab.
      if (isApiError(cause) && cause.status === 404) return
      isLost = isAnswerLost(cause)
      throw cause
    }
  })
  if (isLost) void list.reload()
  if (!ok) return
  asking.value = false
  list.items.value = list.items.value.filter((other) => other.id !== item.id)
  toasts.success(t('feedback.mine.deleted'))
  if (item.is_public) emit('deleted')
  await giveBack()
}

defineExpose({
  reload: list.reload,
  add: (item: FeedbackItem) => (list.error.value ? void list.reload() : (list.items.value = [item, ...list.items.value])),
})
</script>

<template>
  <UiCard :title="t('feedback.mine.title')" tabindex="-1" class="outline-none" data-testid="mine">
    <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length" :empty-message="t('feedback.mine.empty')" :skeleton-count="2" @retry="list.reload()">
      <ul class="divide-y divide-line">
        <li v-for="item in list.items.value" :key="item.id" class="flex flex-col gap-1.5 py-3" :data-feedback-id="item.id">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <p class="text-row break-words text-ink" dir="auto">{{ item.title }}</p>
              <p class="text-caption text-muted">
                {{ t(`feedback.kinds.${item.kind}`) }} · {{ formatDate(item.created_at, locale) }}<template v-if="item.is_public"> · {{ t('feedback.mine.public', { count: formatCount(item.votes, locale) }) }}</template>
              </p>
            </div>
            <FeedbackStatusText :status="item.status" class="mt-0.5 shrink-0" />
          </div>
          <div v-if="item.answer" class="rounded-tile bg-ground px-4 py-3" data-testid="answer">
            <p class="text-caption font-semibold text-muted">{{ t('feedback.mine.answer', { date: formatDate(item.answered_at, locale) }) }}</p>
            <p class="text-body break-words whitespace-pre-wrap text-ink" dir="auto">{{ item.answer }}</p>
          </div>
          <div class="flex flex-wrap items-start justify-between gap-x-4">
            <FeedbackMore v-if="item.body" :label="t('feedback.mine.body')" :context="item.title" :text="item.body" class="min-w-0 flex-1" />
            <UiButton v-if="!readonly" variant="link" class="ms-auto" data-testid="delete" @click="ask(item)">{{ t('common.delete') }}<span class="sr-only"> {{ item.title }}</span></UiButton>
          </div>
        </li>
      </ul>
      <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="list.loadMore()" />
    </UiAsync>
    <UiConfirmDialog
      v-model:open="asking"
      :title="t('feedback.mine.delete_title')"
      :message="t(target?.is_public ? 'feedback.mine.delete_public' : 'feedback.mine.delete_text')"
      :confirm-label="t('common.delete')"
      danger
      :pending="form.pending.value"
      :error="form.error.value"
      @confirm="remove"
    />
  </UiCard>
</template>
