<script setup lang="ts">
// The error state of a detail page. A record that is not there gets a sentence and the way back instead of
// "Try again", which could never work.
const props = defineProps<{ error: unknown; message: string; to: string; label: string }>()

defineEmits<{ retry: [] }>()

const missing = computed(() => isApiError(props.error) && props.error.status === 404)
</script>

<template>
  <UiEmptyState v-if="missing" :message="message" :action-label="label" action-icon="list" :action-to="to" data-testid="missing" />
  <UiErrorState v-else :error="error" @retry="$emit('retry')" />
</template>
