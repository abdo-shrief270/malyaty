<script setup lang="ts">
// Back to the list a page belongs to; the list still has the filters that were set there (useKeptFilter()).
defineProps<{ to: string; label: string }>()
</script>

<template>
  <NuxtLink :to="to" class="mb-2 inline-flex min-h-11 items-center gap-2 rounded-nav text-body font-semibold text-primary hover:text-primary-strong" data-testid="back">
    <UiIcon name="arrow-left" :size="20" directional />
    {{ label }}
  </NuxtLink>
</template>
