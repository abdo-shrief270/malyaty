<script setup lang="ts">
import type { FeedbackStatus } from '../types/feedback'

// What became of a message, in a word. In the panel a new one waits for somebody, so it stands out there.
const props = defineProps<{ status: FeedbackStatus; panel?: boolean }>()

const { t } = useI18n()
const colours = computed(() => ({ new: props.panel ? 'text-attention' : 'text-muted', planned: 'text-primary-strong', done: 'text-positive', declined: 'text-muted' })[props.status])
</script>

<template>
  <span class="text-caption font-semibold" :class="colours" :data-status="status">{{ t(`feedback.${panel ? 'admin.' : ''}status.${status}`) }}</span>
</template>
