<script setup lang="ts">
import { LoaderCircle } from '@lucide/vue'

// Buttons (docs/06-design-system.md section 6): fully round, without an outline. Primary is a `primary` fill with
// white text, secondary a quiet fill (`surface` on the page, `ground` on a card). 40px high, 44 below the `lg` width;
// small ones 34. On a touch screen all answer in 44px (`touch-area`). Always a word, never an icon alone. With `to`
// it is a link that looks like a button.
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
  secondary: 'bg-quiet text-ink hover:bg-line',
  soft: 'bg-primary-soft text-primary-strong hover:bg-line',
  danger: 'bg-danger text-white hover:opacity-90',
  link: 'text-primary underline-offset-4 hover:text-primary-strong hover:underline',
}

const classes = computed(() => [
  // The transparent border is seen only where the system replaces colours (Windows high contrast).
  'touch-area inline-flex items-center justify-center gap-[7px] rounded-full border border-transparent text-button transition-colors',
  'disabled:cursor-not-allowed disabled:opacity-60 aria-disabled:pointer-events-none aria-disabled:opacity-60',
  props.variant === 'link' ? 'min-h-[34px] px-1' : props.size === 'sm' ? 'min-h-[34px] px-3.5' : 'min-h-11 px-[18px] lg:min-h-10',
  variants[props.variant],
  props.block ? 'w-full' : '',
])
</script>

<template>
  <NuxtLink v-if="to && !disabled" :to="to" :class="classes">
    <UiIcon v-if="icon" :name="icon" :size="17" />
    <slot />
  </NuxtLink>
  <button v-else :type="type" :class="classes" :disabled="disabled || loading" :aria-busy="loading || undefined">
    <LoaderCircle v-if="loading" :size="17" :stroke-width="1.75" aria-hidden="true" class="animate-spin motion-reduce:animate-none" />
    <UiIcon v-else-if="icon" :name="icon" :size="17" />
    <slot />
  </button>
</template>
