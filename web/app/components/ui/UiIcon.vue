<script setup lang="ts">
import type { Component } from 'vue'

// One outline icon set (Lucide), 24px with a 1.75px stroke (docs/06-design-system.md section 4). Icons are
// decoration beside a word, so they are hidden from screen readers; an icon-only control names itself with
// <UiIconButton label="...">.
const props = withDefaults(
  defineProps<{
    /** A name from the icon registry (utils/registries.ts), such as `home`. */
    name?: string
    /** Or the component itself. */
    icon?: Component | null
    size?: number
    /** Arrows and chevrons that point "forward" flip in right-to-left. */
    directional?: boolean
  }>(),
  { name: undefined, icon: undefined, size: 24, directional: false },
)

const component = computed(() => props.icon ?? resolveIcon(props.name))
</script>

<template>
  <component
    :is="component"
    v-if="component"
    :size="size"
    :stroke-width="1.75"
    aria-hidden="true"
    focusable="false"
    class="shrink-0"
    :class="{ 'rtl:-scale-x-100': directional }"
  />
</template>
