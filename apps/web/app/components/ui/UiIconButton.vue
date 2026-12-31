<script setup lang="ts">
// A round 40px button that shows only an icon (docs/06: "Icon button: circle, 40"; 44 to the touch). For secondary controls such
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
    class="touch-area inline-flex size-10 shrink-0 items-center justify-center rounded-full bg-quiet text-ink transition-colors hover:bg-line"
    :aria-label="label"
    :title="label"
    :aria-pressed="pressed"
    :aria-expanded="expanded"
    :aria-controls="controls"
  >
    <UiIcon :name="icon" :size="20" />
  </button>
</template>
