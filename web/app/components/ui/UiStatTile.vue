<script setup lang="ts">
// A stat tile: caption label over a figure (docs/06 section 6). Two per row on phones, up to four on wide screens.
withDefaults(defineProps<{ label: string; value?: string | number }>(), { value: undefined })
</script>

<template>
  <div class="rounded-tile bg-surface px-[18px] py-4">
    <p class="text-caption text-muted">{{ label }}</p>
    <p class="text-stat tabular-nums text-ink lg:text-stat-lg"><slot>{{ value }}</slot></p>
  </div>
</template>
