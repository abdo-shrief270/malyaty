<script setup lang="ts">
// Where Claude would be while it is stopped for everybody (`is_paused` of GET /me/ai, or a question that answered `ai_paused`).
// It offers no "try again": nothing would change. `unsent` is what somebody had written, so that it is not lost.
defineProps<{ unsent?: string; photo?: File }>()

const { t } = useI18n()
</script>

<template>
  <div class="flex flex-col gap-2.5" data-testid="claude-paused">
    <template v-if="unsent || photo">
      <ClaudeBubble :text="unsent ?? ''"><slot name="photo" /></ClaudeBubble>
      <p class="self-end text-caption text-muted">{{ t('claude.paused.unsent') }}</p>
    </template>
    <UiNotice :title="t('claude.paused.title')">
      {{ t('claude.paused.text') }}
      <template v-if="$slots.action" #action><slot name="action" /></template>
    </UiNotice>
  </div>
</template>
