<script setup lang="ts">
// The home page's widget `ask_assistant`: a box to write to Claude, which opens the chat with it.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const draft = useAssistantDraft()

async function send(text: string): Promise<void> {
  draft.value = text
  await navigateTo(localePath('/app/assistant'))
}
</script>

<template>
  <ClaudeBox :placeholder="t('assistant.home_placeholder')" @send="send" />
</template>
