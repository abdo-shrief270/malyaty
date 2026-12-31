<script setup lang="ts">
import type { Component } from 'vue'

// A home action: an icon in a 48px circle with its word under it (docs/06 section 6). The circle of the first one of a
// group is `primary` with a white icon; the others are `primary-soft` with a `primary-strong` icon.
const props = withDefaults(defineProps<{ label: string; icon?: string; iconComponent?: Component | null; primary?: boolean; to?: string | null }>(), {
  icon: undefined,
  iconComponent: undefined,
  primary: false,
  to: undefined,
})

const classes = 'group flex min-w-[76px] flex-col items-center gap-1.5 rounded-tile text-center text-button break-words text-ink'
const circle = computed(() => [
  'inline-flex size-12 shrink-0 items-center justify-center rounded-full transition-colors',
  props.primary ? 'bg-primary text-white group-hover:bg-primary-strong' : 'bg-primary-soft text-primary-strong group-hover:bg-line',
])
</script>

<template>
  <NuxtLink v-if="to" :to="to" :class="classes">
    <span :class="circle"><UiIcon :name="icon" :icon="iconComponent" :size="22" /></span>
    <span>{{ label }}</span>
  </NuxtLink>
  <button v-else type="button" :class="classes">
    <span :class="circle"><UiIcon :name="icon" :icon="iconComponent" :size="22" /></span>
    <span>{{ label }}</span>
  </button>
</template>
