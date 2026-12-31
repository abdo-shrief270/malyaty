<script setup lang="ts">
// Claude is on it: some seconds.
defineProps<{ text: string }>()
</script>

<template>
  <p role="status" class="flex min-h-11 items-center gap-3 text-body text-muted" data-testid="claude-thinking">
    <span class="flex gap-1" aria-hidden="true">
      <span v-for="n in 3" :key="n" class="size-2 animate-pulse rounded-full bg-primary motion-reduce:animate-none" :style="{ animationDelay: `${(n - 1) * 200}ms` }" />
    </span>
    {{ text }}
  </p>
</template>
