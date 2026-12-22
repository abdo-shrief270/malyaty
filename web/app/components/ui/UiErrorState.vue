<script setup lang="ts">
// The error state of a screen or a card: one sentence in `ink` and a secondary "Try again" button (docs/06
// section 6). Pass the failed call as `error` and the sentence is worked out (useApiErrorMessage), or pass
// `message`.
const props = withDefaults(defineProps<{ error?: unknown; message?: string; retry?: boolean }>(), { error: undefined, message: undefined, retry: true })

defineEmits<{ retry: [] }>()

const { t } = useI18n()
const describe = useApiErrorMessage()
const text = computed(() => props.message ?? (props.error ? describe(props.error) : t('states.error')))
</script>

<template>
  <div role="alert" class="flex flex-col items-start gap-3 py-2" data-testid="error-state">
    <p class="text-body text-ink">{{ text }}</p>
    <UiButton v-if="retry" variant="secondary" size="sm" @click="$emit('retry')">{{ t('states.retry') }}</UiButton>
  </div>
</template>
