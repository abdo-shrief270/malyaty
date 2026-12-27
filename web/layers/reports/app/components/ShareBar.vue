<script setup lang="ts">
// How much of the whole something is: a bar on a track that stands for all of it. It starts where the text starts.
// Decoration: the share stands beside it as text. `share` is in hundredths of a percent.
defineProps<{ share: number; thin?: boolean }>()
</script>

<template>
  <svg class="block w-full overflow-visible rtl:-scale-x-100" :height="thin ? 6 : 10" aria-hidden="true" focusable="false" data-testid="share-bar">
    <rect width="100%" height="100%" rx="3" class="fill-line" />
    <rect v-if="share" :width="`${Math.max(share / 100, 0.8)}%`" height="100%" rx="3" class="fill-primary" />
  </svg>
</template>
