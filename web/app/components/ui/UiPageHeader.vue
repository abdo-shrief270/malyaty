<script setup lang="ts">
// The heading of a page: an optional caption (a greeting) over the page title, and the page's main actions at
// the end (docs/06: page title 26 / 800).
withDefaults(defineProps<{ title: string; caption?: string }>(), { caption: undefined })
</script>

<template>
  <header class="mb-[22px] flex flex-wrap items-center justify-between gap-4">
    <div class="min-w-0">
      <p v-if="caption" class="text-caption text-muted">{{ caption }}</p>
      <h1 class="text-page-title break-words text-ink" data-testid="page-title">{{ title }}</h1>
    </div>
    <div v-if="$slots.actions" class="flex flex-wrap items-center gap-3"><slot name="actions" /></div>
  </header>
</template>
