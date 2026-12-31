<script setup lang="ts">
// A few amounts of a whole as bars, each with its name, its value and its share in words: the bar only shows what is written
// over it, so a screen reader needs nothing else.
defineProps<{ rows: { key: string; name: string; value: string; /** Of the whole, 0 to 100; null draws no bar. */ percent: number | null; note?: string }[] }>()
</script>

<template>
  <ul>
    <li v-for="row in rows" :key="row.key" class="flex flex-col gap-1.5 py-2.5" :data-row="row.key">
      <p class="flex items-baseline justify-between gap-3 text-body">
        <span class="min-w-0 font-semibold break-words text-ink">{{ row.name }}</span>
        <span class="shrink-0 tabular-nums whitespace-nowrap text-muted"><bdi class="font-semibold text-ink">{{ row.value }}</bdi><template v-if="row.note"> · <bdi>{{ row.note }}</bdi></template></span>
      </p>
      <div v-if="row.percent !== null" aria-hidden="true" class="h-2 overflow-hidden rounded-full bg-line">
        <div class="h-full rounded-full bg-primary forced-colors:bg-[CanvasText]" :style="{ width: `${Math.min(100, Math.max(0, row.percent))}%` }" />
      </div>
    </li>
  </ul>
</template>
