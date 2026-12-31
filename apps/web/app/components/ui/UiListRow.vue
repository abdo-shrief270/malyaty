<script setup lang="ts">
// One row of a list card: title, caption under it, and something at the end (an amount, a status, actions).
// 68px high or more (docs/06 section 6).
withDefaults(defineProps<{ title?: string; caption?: string }>(), { title: undefined, caption: undefined })
</script>

<template>
  <li class="flex min-h-[68px] flex-wrap items-center gap-x-4 gap-y-2 py-3">
    <div v-if="$slots.start" class="shrink-0"><slot name="start" /></div>
    <div class="min-w-0 flex-1">
      <p class="text-row break-words text-ink"><slot name="title">{{ title }}</slot></p>
      <p v-if="caption || $slots.caption" class="text-caption break-words text-muted"><slot name="caption">{{ caption }}</slot></p>
    </div>
    <div v-if="$slots.end" class="flex shrink-0 flex-wrap items-center gap-2"><slot name="end" /></div>
  </li>
</template>
