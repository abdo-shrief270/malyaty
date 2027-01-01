<script setup lang="ts">
import type { ApiPage } from '~/types/api'
import type { AssistantChat } from '../types/assistant'

// The chats of before: open one, or delete it for good.
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ choose: [id: string]; deleted: [id: string] }>()

const { t, locale } = useI18n()
const api = useWorkspaceApi()
const list = useCursorList<AssistantChat>((cursor) => api.get<ApiPage<AssistantChat>>('/assistant/conversations', { query: { cursor, limit: 25 } }))
const form = useFormSubmit()
const asking = ref<string | null>(null)

watch(open, (value) => {
  asking.value = null
  form.clear()
  if (value) void list.reload()
})

function choose(id: string): void {
  open.value = false
  emit('choose', id)
}
async function remove(id: string): Promise<void> {
  const { ok } = await form.run(() => api.delete(`/assistant/conversations/${id}`))
  if (!ok) return
  asking.value = null
  list.items.value = list.items.value.filter((chat) => chat.id !== id)
  emit('deleted', id)
}
</script>

<template>
  <UiDialog v-model:open="open" :title="t('assistant.chats.title')">
    <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length" @retry="list.reload()">
      <template #empty><p class="text-body text-muted" data-testid="no-chats">{{ t('assistant.chats.empty') }}</p></template>
      <ul class="flex flex-col" data-testid="chats">
        <li v-for="chat in list.items.value" :key="chat.id" class="border-b border-line py-1 last:border-0" :data-chat="chat.id">
          <div v-if="asking === chat.id" class="flex flex-col gap-2 py-2">
            <p class="text-body">{{ t('assistant.chats.delete_text') }}</p>
            <UiNotice v-if="form.error.value" kind="danger">{{ form.error.value }}</UiNotice>
            <div class="flex gap-2">
              <UiButton variant="danger" size="sm" :loading="form.pending.value" data-testid="delete-chat-yes" @click="remove(chat.id)">{{ t('assistant.chats.delete') }}</UiButton>
              <UiButton variant="secondary" size="sm" :disabled="form.pending.value" @click="asking = null">{{ t('assistant.chats.keep') }}</UiButton>
            </div>
          </div>
          <div v-else class="flex items-center gap-2">
            <button type="button" class="min-h-14 min-w-0 flex-1 text-start" data-testid="open-chat" @click="choose(chat.id)">
              <span class="block truncate text-row"><bdi>{{ chat.title || t('assistant.photo.sent') }}</bdi></span>
              <span class="block text-caption text-muted">{{ formatDateTime(chat.last_message_at, locale) }}</span>
            </button>
            <UiIconButton icon="trash" :label="t('assistant.chats.delete_named', { title: chat.title })" data-testid="delete-chat" @click="asking = chat.id" />
          </div>
        </li>
      </ul>
      <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="list.loadMore()" />
    </UiAsync>
    <template #actions><UiButton variant="secondary" @click="open = false">{{ t('assistant.chats.close') }}</UiButton></template>
  </UiDialog>
</template>
