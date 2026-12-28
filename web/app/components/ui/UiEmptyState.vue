<script setup lang="ts">
// The empty state: one sentence and, when there is something to do about it, one action tile (docs/06 section 6).
withDefaults(defineProps<{ message: string; actionLabel?: string; actionIcon?: string; actionTo?: string }>(), {
  actionLabel: undefined,
  actionIcon: 'plus',
  actionTo: undefined,
})

defineEmits<{ action: [] }>()
</script>

<template>
  <div class="flex flex-col items-start gap-4 py-2" data-testid="empty-state">
    <p class="text-body text-muted">{{ message }}</p>
    <UiActionTile v-if="actionLabel" primary :label="actionLabel" :icon="actionIcon" :to="actionTo" @click="$emit('action')" />
  </div>
</template>
