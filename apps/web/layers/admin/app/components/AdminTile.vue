<script setup lang="ts">
// A figure of the panel: the label over it and, if it needs one, a line that says what it is of. One that asks for itself
// shows here that it is loading or that it failed.
withDefaults(defineProps<{ label: string; value?: string; note?: string; pending?: boolean; error?: unknown }>(), { value: undefined, note: undefined, pending: false, error: undefined })
defineEmits<{ retry: [] }>()

const { t } = useI18n()
</script>

<template>
  <div class="rounded-tile bg-surface px-[18px] py-4">
    <p class="text-caption text-muted">{{ label }}</p>
    <template v-if="pending">
      <span class="sr-only" role="status">{{ t('states.loading') }}</span>
      <div aria-hidden="true" class="mt-2 h-6 w-20 animate-pulse rounded-full bg-line motion-reduce:animate-none" />
    </template>
    <div v-else-if="error" role="alert" class="flex flex-col items-start" data-testid="tile-error">
      <p class="text-body text-ink">{{ t('states.error') }}</p>
      <UiButton variant="link" class="-ms-1" @click="$emit('retry')">{{ t('states.retry') }}<span class="sr-only"> {{ label }}</span></UiButton>
    </div>
    <template v-else>
      <p class="text-stat break-words tabular-nums text-ink first-letter:uppercase lg:text-stat-lg">{{ value }}</p>
      <p v-if="note" class="text-caption font-semibold text-muted">{{ note }}</p>
    </template>
  </div>
</template>
