<script setup lang="ts">
// The empty state: one sentence and, when there is something to do about it, one button (docs/06 section 6).
withDefaults(defineProps<{ message: string; actionLabel?: string; actionIcon?: string; actionTo?: string }>(), {
  actionLabel: undefined,
  actionIcon: 'plus',
  actionTo: undefined,
})

defineEmits<{ action: [] }>()

// Among the cards of a home page that has a hero, the button is a quiet one.
const place = useWidgetPlace()
const isQuiet = computed(() => !!place?.isCalm.value)
</script>

<template>
  <div class="flex flex-col items-start gap-4 py-2" data-testid="empty-state">
    <p class="text-body text-muted">{{ message }}</p>
    <UiButton v-if="actionLabel" :variant="isQuiet ? 'secondary' : 'primary'" :size="isQuiet ? 'sm' : 'md'" :icon="actionIcon" :to="actionTo" @click="$emit('action')">{{ actionLabel }}</UiButton>
  </div>
</template>
