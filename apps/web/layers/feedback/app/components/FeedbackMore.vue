<script setup lang="ts">
// The longer text of a message, folded. It is text: not HTML, and what looks like a link in it is none.
defineProps<{ label: string; text: string; context: string }>()
</script>

<template>
  <details class="group text-caption">
    <summary class="inline-flex min-h-11 cursor-pointer list-none items-center gap-1 rounded-nav font-semibold text-muted hover:text-ink lg:min-h-8">
      {{ label }}<span class="sr-only">: {{ context }}</span>
      <UiIcon name="chevron-down" :size="16" class="transition-transform group-open:rotate-180 motion-reduce:transition-none" />
    </summary>
    <p class="text-body break-words whitespace-pre-wrap text-ink" dir="auto">{{ text }}</p>
  </details>
</template>
