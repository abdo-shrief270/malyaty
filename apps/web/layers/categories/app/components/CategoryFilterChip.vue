<script setup lang="ts">
// A filter that is on or off (docs/06 section 6: chips are for filters). On is said by the tick and by aria-pressed.
defineProps<{ label: string; pressed: boolean }>()
</script>

<template>
  <button
    type="button"
    class="touch-area inline-flex min-h-[34px] items-center gap-1.5 rounded-full px-[13px] text-button transition-colors"
    :class="pressed ? 'bg-primary-soft text-primary-strong' : 'bg-quiet font-medium text-ink hover:bg-line'"
    :aria-pressed="pressed"
  >
    <UiIcon v-if="pressed" name="check" :size="17" />
    {{ label }}
  </button>
</template>
