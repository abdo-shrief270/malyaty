<script setup lang="ts">
// Why the record of a page is not there: it is gone, or it did not load.
const props = defineProps<{ error: unknown; gone: string }>()
defineEmits<{ retry: [] }>()

const isMissing = computed(() => isGone(props.error))
</script>

<template>
  <UiErrorState v-if="isMissing" :message="gone" :retry="false" data-testid="gone" />
  <UiErrorState v-else :error="error" @retry="$emit('retry')" />
</template>
