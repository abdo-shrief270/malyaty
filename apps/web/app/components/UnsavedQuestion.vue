<script setup lang="ts">
import type { UnsavedGuard } from '../composables/useUnsavedGuard'

// "Leave without saving?", for useUnsavedGuard(). `message` and `stay` are for what is not typed, such as files.
defineProps<{ guard: UnsavedGuard; message?: string; stay?: string }>()

const { t } = useI18n()
</script>

<template>
  <!-- Locked, so that only the answer closes it: the browser tells a moment late that it closed a dialog itself, and that
       would take away the question somebody was asked again meanwhile. -->
  <UiDialog :open="guard.asking.value" :title="t('unsaved.title')" :description="message ?? t('unsaved.text')" locked data-testid="unsaved" @cancel="guard.stay()" @click.self="guard.stay()">
    <template #actions>
      <UiButton variant="secondary" size="sm" data-testid="cancel" @click="guard.stay()">{{ stay ?? t('unsaved.stay') }}</UiButton>
      <UiButton variant="danger" size="sm" data-testid="confirm" @click="guard.leave()">{{ t('unsaved.leave') }}</UiButton>
    </template>
  </UiDialog>
</template>
