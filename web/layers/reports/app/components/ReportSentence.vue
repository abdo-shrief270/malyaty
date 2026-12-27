<script setup lang="ts">
// The first thing of a report: the number a person asks for in one sentence, and under it what it is compared with.
defineProps<{ text: string; note?: string | null }>()
</script>

<template>
  <div class="flex flex-col gap-1">
    <h2 class="max-w-3xl text-stat wrap-anywhere text-ink lg:text-stat-lg" data-testid="report-sentence">{{ text }}</h2>
    <p v-if="note" class="text-body wrap-anywhere text-muted" data-testid="report-previous">{{ note }}</p>
    <slot />
  </div>
</template>
