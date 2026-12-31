<script setup lang="ts">
// The lock of a private account, always with its word.
withDefaults(defineProps<{ long?: boolean }>(), { long: false })
const { t } = useI18n()
</script>

<template>
  <span class="inline-flex items-center gap-1 text-caption font-semibold text-muted" data-testid="private-mark">
    <UiIcon name="lock" :size="16" />
    {{ t(long ? 'accounts.private_long' : 'accounts.private') }}
  </span>
</template>
