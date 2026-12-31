<script setup lang="ts">
// How much of a whole is there: green where it is money that came in, `plain` where it is only how far something is. The words beside it say the same, so a screen reader is spared the bar.
defineProps<{ percent: number; plain?: boolean }>()
</script>

<template>
  <div class="h-2 overflow-hidden rounded-full bg-line" aria-hidden="true">
    <div class="h-full rounded-full" :class="plain ? 'bg-primary' : 'bg-positive'" :style="{ inlineSize: `${percent}%` }" />
  </div>
</template>
