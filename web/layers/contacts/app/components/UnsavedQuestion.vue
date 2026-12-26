<script setup lang="ts">
import type { UnsavedGuard } from '../composables/useUnsavedGuard'

// "Leave without saving?", for useUnsavedGuard().
defineProps<{ guard: UnsavedGuard; message?: string }>()

const { t } = useI18n()
</script>

<template>
  <UiConfirmDialog
    :open="guard.asking.value"
    :title="t('contacts.unsaved.title')"
    :message="message ?? t('contacts.unsaved.text')"
    :confirm-label="t('contacts.unsaved.leave')"
    danger
    data-testid="unsaved"
    @update:open="(open: boolean) => open || guard.stay()"
    @confirm="guard.leave()"
  />
</template>
