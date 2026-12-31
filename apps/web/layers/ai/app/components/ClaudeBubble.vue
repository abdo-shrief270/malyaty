<script setup lang="ts">
// What the user wrote, on their side of the page.
defineProps<{ text: string }>()
</script>

<template>
  <p class="max-w-[85%] self-end rounded-tile rounded-ee-md bg-primary-soft px-4 py-2.5 text-body break-words whitespace-pre-wrap text-ink" dir="auto" data-testid="claude-bubble">{{ text }}</p>
</template>
