<script setup lang="ts">
import type { Component } from 'vue'

// An action tile: an icon over a word, at least 100px high (docs/06 section 6). The first tile of a group is
// `primary` (white on `primary`); the others are `primary-soft` with `primary-strong` text.
const props = withDefaults(defineProps<{ label: string; icon?: string; iconComponent?: Component | null; primary?: boolean; to?: string | null }>(), {
  icon: undefined,
  iconComponent: undefined,
  primary: false,
  to: undefined,
})

const classes = computed(() => [
  'flex min-h-[100px] flex-col items-center justify-center gap-2 rounded-card px-3 py-4 text-center text-button break-words transition-colors sm:min-w-[120px]',
  props.primary ? 'bg-primary text-white hover:bg-primary-strong' : 'bg-primary-soft text-primary-strong hover:bg-line',
])
</script>

<template>
  <NuxtLink v-if="to" :to="to" :class="classes">
    <UiIcon :name="icon" :icon="iconComponent" :size="28" />
    <span>{{ label }}</span>
  </NuxtLink>
  <button v-else type="button" :class="classes">
    <UiIcon :name="icon" :icon="iconComponent" :size="28" />
    <span>{{ label }}</span>
  </button>
</template>
