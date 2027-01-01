<script setup lang="ts">
// How much of something is used or there, 0 to 100. The words beside it say the same, so a screen reader is spared the bar.
withDefaults(defineProps<{ percent: number; kind?: 'primary' | 'attention' | 'positive' }>(), { kind: 'primary' })
const colours = { primary: 'bg-primary', attention: 'bg-attention', positive: 'bg-positive' } as const
</script>

<template>
  <div class="h-2 overflow-hidden rounded-full bg-line" aria-hidden="true" data-testid="budget-bar" :data-percent="percent">
    <div class="h-full rounded-full" :class="colours[kind]" :style="{ inlineSize: `${percent}%` }" />
  </div>
</template>
