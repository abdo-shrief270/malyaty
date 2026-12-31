<script setup lang="ts">
// What the user wrote, on their side of the page. The slot is for a photo that came with it.
defineProps<{ text: string }>()
</script>

<template>
  <div class="flex max-w-[85%] flex-col items-end gap-1.5 self-end" data-testid="claude-bubble">
    <slot />
    <p v-if="text" class="max-w-full rounded-tile rounded-ee-md bg-primary-soft px-4 py-2.5 text-body break-words whitespace-pre-wrap text-ink" dir="auto">{{ text }}</p>
  </div>
</template>
