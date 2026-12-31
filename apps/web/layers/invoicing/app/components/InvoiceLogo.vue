<script setup lang="ts">
// The logo on an invoice, or the first letter of the name without one, as on the PDF.
const props = defineProps<{ name: string; src?: string | null; large?: boolean }>()

/** The link of a picture ends after a few minutes: then the letter is there again. */
const failed = ref('')
const isShown = computed(() => !!props.src && failed.value !== props.src)
</script>

<template>
  <span class="flex shrink-0 items-center justify-center overflow-hidden rounded-nav" :class="[large ? 'size-16' : 'size-11', isShown ? '' : 'bg-ink text-white']" aria-hidden="true">
    <img v-if="isShown" :src="src!" alt="" referrerpolicy="no-referrer" class="size-full object-contain" data-testid="logo" @error="failed = src!">
    <span v-else class="font-extrabold" :class="large ? 'text-page-title' : 'text-stat'">{{ initial(name) }}</span>
  </span>
</template>
