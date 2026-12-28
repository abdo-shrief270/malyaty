<script setup lang="ts">
// A filter that is on or off (docs/06 section 6: chips are for filters). On is said by the tick and by aria-pressed.
defineProps<{ label: string; pressed: boolean }>()
</script>

<template>
  <button
    type="button"
    class="inline-flex min-h-11 items-center gap-1.5 rounded-full px-4 text-body transition-colors"
    :class="pressed ? 'bg-primary-soft font-bold text-primary-strong' : 'bg-ground font-medium text-ink hover:bg-line'"
    :aria-pressed="pressed"
  >
    <UiIcon v-if="pressed" name="check" :size="18" />
    {{ label }}
  </button>
</template>
