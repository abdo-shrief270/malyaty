<script setup lang="ts">
// A count beside a navigation entry or a heading: a `primary` pill (docs/06 section 6, "count badges").
defineProps<{ count: number; label?: string }>()
</script>

<template>
  <span class="inline-flex min-w-[34px] items-center justify-center rounded-full bg-primary px-2 text-caption font-bold tabular-nums text-white" :aria-label="label">
    {{ count }}
  </span>
</template>
