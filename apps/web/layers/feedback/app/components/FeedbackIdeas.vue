<script setup lang="ts">
import type { FeedbackIdea } from '../types/feedback'
import type { ApiData, ApiPage } from '~/types/api'

// The ideas an admin made public, most wanted first; one's own among them is marked, and there is nothing to tap on it. A tap says "I want it too", another takes that back. An idea stays
// where it is when its number changes.
defineProps<{ readonly?: boolean }>()

const { t, locale } = useI18n()
const api = useApi()
const toasts = useToasts()
const describe = useApiErrorMessage()

const list = useCursorList<FeedbackIdea>((cursor) => api.get<ApiPage<FeedbackIdea>>('/feedback', { query: { scope: 'ideas', cursor, limit: 10 } }))
const busy = ref<string | null>(null)

async function vote(idea: FeedbackIdea): Promise<void> {
  if (busy.value) return
  busy.value = idea.id
  const giveBack = rowPlace('data-idea-id', idea.id, '[data-testid="ideas"]')
  try {
    const path = `/feedback/${idea.id}/vote`
    const { data } = await (idea.has_voted ? api.delete<ApiData<FeedbackIdea>>(path) : api.post<ApiData<FeedbackIdea>>(path))
    list.items.value = list.items.value.map((item) => (item.id === data.id ? data : item))
  } catch (cause) {
    const isGone = isApiError(cause) && cause.status === 404
    toasts.error(isGone ? t('feedback.ideas.gone') : describe(cause))
    if (isGone) list.items.value = list.items.value.filter((item) => item.id !== idea.id)
    else if (isAnswerLost(cause)) await list.reload()
  } finally {
    busy.value = null
  }
  await giveBack()
}

defineExpose({ reload: list.reload })
</script>

<template>
  <UiCard :title="t('feedback.ideas.title')" :description="readonly ? undefined : t('feedback.ideas.text')" tabindex="-1" class="outline-none" data-testid="ideas">
    <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length" :empty-message="t('feedback.ideas.empty')" @retry="list.reload()">
      <ul class="divide-y divide-line">
        <li v-for="idea in list.items.value" :key="idea.id" class="flex items-center gap-3 py-3" :data-idea-id="idea.id">
          <div class="min-w-0 flex-1">
            <p class="text-row break-words text-ink"><bdi>{{ idea.title }}</bdi></p>
            <p v-if="idea.is_mine" class="text-caption text-muted">{{ t('feedback.ideas.mine') }}</p>
            <FeedbackStatusText :status="idea.status" />
            <FeedbackMore v-if="idea.body" :label="t('feedback.more')" :context="idea.title" :text="idea.body" />
          </div>
          <FeedbackVotes v-if="readonly || idea.is_mine" :votes="idea.votes" />
          <button
            v-else
            type="button"
            class="inline-flex min-h-11 shrink-0 items-center gap-1.5 rounded-full border border-transparent px-3.5 text-button transition-colors"
            :class="idea.has_voted ? 'bg-primary-soft text-primary-strong' : 'bg-quiet text-ink hover:bg-line'"
            :aria-pressed="idea.has_voted"
            :aria-label="t('feedback.ideas.want', { title: idea.title, count: formatCount(idea.votes, locale) })"
            :aria-busy="busy === idea.id || undefined"
            data-testid="vote"
            @click="vote(idea)"
          >
            <UiIcon name="thumbs-up" :size="17" />
            <span class="tabular-nums">{{ formatCount(idea.votes, locale) }}</span>
          </button>
        </li>
      </ul>
      <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="list.loadMore()" />
    </UiAsync>
  </UiCard>
</template>
