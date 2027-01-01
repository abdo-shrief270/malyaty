<script setup lang="ts">
// How many people want an idea.
defineProps<{ votes: number }>()

const { t, locale } = useI18n()
</script>

<template>
  <span class="inline-flex items-center gap-1.5 text-button text-ink" data-testid="votes">
    <UiIcon name="thumbs-up" :size="16" class="text-muted" />
    <span aria-hidden="true" class="tabular-nums">{{ formatCount(votes, locale) }}</span>
    <span class="sr-only">{{ t('feedback.votes', { count: formatCount(votes, locale) }) }}</span>
  </span>
</template>
