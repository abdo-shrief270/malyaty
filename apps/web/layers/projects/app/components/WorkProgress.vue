<script setup lang="ts">
// How much of a whole is there. The words beside it say the same, so a screen reader is spared the bar.
defineProps<{ percent: number }>()
</script>

<template>
  <div class="h-2 overflow-hidden rounded-full bg-line" aria-hidden="true">
    <div class="h-full rounded-full bg-positive" :style="{ inlineSize: `${percent}%` }" />
  </div>
</template>
