<script setup lang="ts">
// The home page's widget `ask_assistant`: a box to write to Claude or send it a photo, which opens the chat with it.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const draft = useAssistantDraft()
const photo = shallowRef<File | null>(null)

async function send(text: string, photo: File | null): Promise<void> {
  draft.value = { text, photo }
  await navigateTo(localePath('/app/assistant'))
}
</script>

<template>
  <ClaudeBox v-model:photo="photo" photos :placeholder="t('assistant.home_placeholder')" @send="send" />
</template>
