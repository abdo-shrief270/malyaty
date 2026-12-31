<script setup lang="ts">
// One answer to tap. With `pressed` it is one of several that can be on together; without, a tap is the answer.
withDefaults(defineProps<{ icon?: string; title: string; text?: string; pressed?: boolean; tall?: boolean }>(), { icon: undefined, text: undefined, pressed: undefined, tall: false })
</script>

<template>
  <button
    type="button"
    class="flex min-h-[68px] w-full items-center gap-3.5 rounded-tile px-4 py-3 text-start transition-colors"
    :class="[pressed ? 'bg-primary-soft' : 'bg-surface hover:bg-line', tall ? 'sm:flex-col sm:items-start sm:p-5' : '']"
    :aria-pressed="pressed"
  >
    <span v-if="icon" class="inline-flex size-11 shrink-0 items-center justify-center rounded-full text-primary-strong" :class="pressed ? 'bg-ground' : 'bg-primary-soft'"><UiIcon :name="icon" :size="22" /></span>
    <span class="min-w-0 flex-1">
      <span class="block text-row font-bold text-ink">{{ title }}</span>
      <span v-if="text" class="block text-caption text-muted">{{ text }}</span>
    </span>
    <template v-if="pressed !== undefined">
      <span v-if="pressed" class="inline-flex size-[26px] shrink-0 items-center justify-center rounded-full bg-primary text-white"><UiIcon name="check" :size="16" /></span>
      <span v-else class="mx-0.5 size-[22px] shrink-0 rounded-full border-2 border-muted/70" />
    </template>
  </button>
</template>
