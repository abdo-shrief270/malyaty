<script setup lang="ts">
import type { Component } from 'vue'

// One entry of the side navigation: icon, label and an optional count. The active entry sits on `primary-soft`
// in `primary-strong` (docs/06 section 6) and is announced as the current page.
const props = withDefaults(
  defineProps<{
    to: string
    label: string
    icon?: Component | null
    iconName?: string
    badge?: number | null
    /** Active only on exactly this path (the home entry), not on the pages below it. */
    exact?: boolean
    /** A module that is off: shown faded (docs/04, "Faded section"). */
    faded?: boolean
  }>(),
  { icon: undefined, iconName: undefined, badge: null, exact: false, faded: false },
)

const route = useRoute()
const trim = (path: string): string => path.replace(/\/+$/, '') || '/'
const active = computed(() => {
  const here = trim(route.path)
  const target = trim(props.to.split(/[?#]/)[0] ?? '')
  return here === target || (!props.exact && here.startsWith(`${target}/`))
})
</script>

<template>
  <NuxtLink
    :to="to"
    class="flex min-h-11 items-center gap-3 rounded-nav px-3 text-body transition-colors"
    :class="[active ? 'bg-primary-soft font-bold text-primary-strong' : 'font-medium text-ink hover:bg-line', faded && !active ? 'text-muted' : '']"
    :aria-current="active ? 'page' : undefined"
  >
    <UiIcon :icon="icon" :name="iconName" :size="22" :class="active ? '' : 'text-muted'" />
    <span class="min-w-0 flex-1 truncate">{{ label }}</span>
    <UiBadge v-if="badge" :count="badge" />
  </NuxtLink>
</template>
