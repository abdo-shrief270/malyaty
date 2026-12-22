<script setup lang="ts">
// One fact of a detail page, inside a <dl>: the label over the value.
defineProps<{ label: string }>()
</script>

<template>
  <div class="min-w-0">
    <dt class="text-caption text-muted">{{ label }}</dt>
    <dd class="text-body break-words text-ink"><slot /></dd>
  </div>
</template>
