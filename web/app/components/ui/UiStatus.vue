<script setup lang="ts">
// Status text: a word at caption size and weight 600 (docs/06 section 6). The word says the state; the colour
// only supports it. Chips are for filters, not for statuses.
withDefaults(defineProps<{ kind?: 'neutral' | 'positive' | 'attention' | 'danger' }>(), { kind: 'neutral' })

const colours = { neutral: 'text-muted', positive: 'text-positive', attention: 'text-attention', danger: 'text-danger' } as const
</script>

<template>
  <span class="text-caption font-semibold" :class="colours[kind]"><slot /></span>
</template>
