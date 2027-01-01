<script setup lang="ts">
// The home page's widget `ask_assistant`: a box to write to Claude, which opens the chat with it.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const draft = useAssistantDraft()
const claude = useClaude()
onMounted(() => claude.load())

const text = ref('')
const guard = useUnsavedGuard(() => !!text.value.trim())

async function send(words: string): Promise<void> {
  draft.value = words
  // The chat has them from here on.
  text.value = ''
  await navigateTo(localePath('/app/assistant'))
}
</script>

<template>
  <div>
    <ClaudePaused v-if="claude.isPaused.value" :unsent="text.trim() || undefined" />
    <ClaudeBox v-else v-model="text" :placeholder="t('assistant.home_placeholder')" @send="send" />
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
