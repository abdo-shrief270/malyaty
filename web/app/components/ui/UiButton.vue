<script setup lang="ts">
import { LoaderCircle } from '@lucide/vue'

// Buttons (docs/06-design-system.md section 6): primary is a `primary` fill with white text, secondary is the
// ground with a `line` border. All are 44px high or more; a primary action is 48. Always a word, never an icon
// alone. With `to` it is a link that looks like a button.
const props = withDefaults(
  defineProps<{
    variant?: 'primary' | 'secondary' | 'soft' | 'danger' | 'link'
    size?: 'md' | 'sm'
    type?: 'button' | 'submit'
    /** A path with its language prefix (from localePath()). */
    to?: string
    /** Icon name from the registry, shown before the word. */
    icon?: string
    loading?: boolean
    disabled?: boolean
    /** Full width of its container. */
    block?: boolean
  }>(),
  { variant: 'primary', size: 'md', type: 'button', to: undefined, icon: undefined, loading: false, disabled: false, block: false },
)

const variants: Record<string, string> = {
  primary: 'bg-primary text-white hover:bg-primary-strong',
  secondary: 'border border-line bg-ground text-ink hover:bg-surface',
  soft: 'bg-primary-soft text-primary-strong hover:bg-line',
  danger: 'bg-danger text-white hover:opacity-90',
  link: 'text-primary underline-offset-4 hover:text-primary-strong hover:underline',
}

const classes = computed(() => [
  'inline-flex items-center justify-center gap-2 text-button transition-colors',
  'disabled:cursor-not-allowed disabled:opacity-60 aria-disabled:pointer-events-none aria-disabled:opacity-60',
  props.variant === 'link' ? 'min-h-11 rounded-nav px-1' : props.size === 'sm' ? 'min-h-11 rounded-button-sm px-4' : 'min-h-12 rounded-button px-5',
  variants[props.variant],
  props.block ? 'w-full' : '',
])
</script>

<template>
  <NuxtLink v-if="to && !disabled" :to="to" :class="classes">
    <UiIcon v-if="icon" :name="icon" :size="20" />
    <slot />
  </NuxtLink>
  <button v-else :type="type" :class="classes" :disabled="disabled || loading" :aria-busy="loading || undefined">
    <LoaderCircle v-if="loading" :size="20" :stroke-width="1.75" aria-hidden="true" class="animate-spin motion-reduce:animate-none" />
    <UiIcon v-else-if="icon" :name="icon" :size="20" />
    <slot />
  </button>
</template>
