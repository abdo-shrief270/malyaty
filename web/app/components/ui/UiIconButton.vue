<script setup lang="ts">
// A round 48px button that shows only an icon (docs/06: "Icon button: circle, 48"). For secondary controls such
// as close and menu; main actions use <UiButton> with a word. `label` is what a screen reader says.
withDefaults(defineProps<{ icon: string; label: string; pressed?: boolean; expanded?: boolean; controls?: string }>(), {
  pressed: undefined,
  expanded: undefined,
  controls: undefined,
})
</script>

<template>
  <button
    type="button"
    class="inline-flex size-12 shrink-0 items-center justify-center rounded-full bg-surface text-ink transition-colors hover:bg-line"
    :aria-label="label"
    :title="label"
    :aria-pressed="pressed"
    :aria-expanded="expanded"
    :aria-controls="controls"
  >
    <UiIcon :name="icon" />
  </button>
</template>
