<script setup lang="ts">
// The first letter of a name on `primary-soft`: a workspace or a person without a picture.
withDefaults(defineProps<{ name?: string | null; size?: 'md' | 'sm' }>(), { name: undefined, size: 'md' })
</script>

<template>
  <span
    aria-hidden="true"
    class="inline-flex shrink-0 items-center justify-center bg-primary-soft font-bold text-primary-strong"
    :class="size === 'sm' ? 'size-8 rounded-nav text-caption' : 'size-10 rounded-nav text-button'"
  >
    {{ initial(name) }}
  </span>
</template>
