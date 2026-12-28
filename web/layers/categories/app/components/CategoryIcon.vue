<script setup lang="ts">
// The icon of a category in its colour, on a round ground (docs/06 section 2: the colour is a tint of the icon, never
// a background). Without an icon, or with a name this client does not know, a neutral icon shows. It is decoration:
// put the category's name beside it.
//
//   <CategoryIcon :icon="category.icon" :color="category.color" />
withDefaults(defineProps<{ icon?: string | null; color?: string | null; size?: 'sm' | 'md'; muted?: boolean }>(), { icon: null, color: null, size: 'md', muted: false })
</script>

<template>
  <span
    class="inline-flex shrink-0 items-center justify-center rounded-full text-muted"
    :class="size === 'sm' ? 'size-6' : 'size-11 bg-ground'"
    :style="color && !muted ? { color } : undefined"
    aria-hidden="true"
    :data-icon="resolveIcon(icon) ? icon : 'neutral'"
  >
    <UiIcon :icon="resolveIcon(icon) ?? neutralCategoryIcon" :size="22" />
  </span>
</template>
