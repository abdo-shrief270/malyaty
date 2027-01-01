<script setup lang="ts">
// The home page's widget `ask_assistant`: a box to write to Claude or send it a photo, which opens the chat with it.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const draft = useAssistantDraft()
const claude = useClaude()
const { state: support } = useImpersonation()
onMounted(() => claude.load())

const text = ref('')
const photo = shallowRef<File | null>(null)
const guard = useUnsavedGuard(() => !!text.value.trim() || photo.value !== null)

async function send(words: string, picture: File | null): Promise<void> {
  draft.value = { text: words, photo: picture }
  // The chat has them from here on.
  text.value = ''
  photo.value = null
  await navigateTo(localePath('/app/assistant'))
}
</script>

<template>
  <div>
    <ClaudeSupport v-if="support.active" />
    <ClaudePaused v-else-if="claude.isPaused.value" :unsent="text.trim() || undefined" :photo="photo ?? undefined">
      <template v-if="photo" #photo><AssistantPhoto :load="() => photo!" /></template>
    </ClaudePaused>
    <ClaudeBox v-else v-model="text" v-model:photo="photo" photos :placeholder="t('assistant.home_placeholder')" @send="send" />
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
