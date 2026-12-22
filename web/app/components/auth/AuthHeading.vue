<script setup lang="ts">
// The heading of an auth screen: the page title and one plain sentence under it.
withDefaults(defineProps<{ title: string; text?: string }>(), { text: undefined })
</script>

<template>
  <div class="mb-6">
    <h1 class="text-page-title text-ink" data-testid="page-title">{{ title }}</h1>
    <p v-if="text" class="mt-1 text-body text-muted">{{ text }}</p>
  </div>
</template>
