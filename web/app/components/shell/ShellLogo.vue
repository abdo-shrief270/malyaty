<script setup lang="ts">
import { NuxtLink } from '#components'

// The logo: the Coin mark (the letter م as a coin with a tail, docs/06-design-system.md section 9) in white on a
// `primary` tile, and the product name beside it as text from the `app.name` key, never as artwork.
withDefaults(defineProps<{ to?: string; size?: 'md' | 'lg' }>(), { to: undefined, size: 'md' })

const { t } = useI18n()
</script>

<template>
  <component :is="to ? NuxtLink : 'span'" :to="to" class="inline-flex items-center gap-2.5 rounded-nav text-ink">
    <span class="inline-flex shrink-0 items-center justify-center rounded-[28%] bg-primary" :class="size === 'lg' ? 'size-12' : 'size-9'">
      <svg viewBox="0 0 100 100" class="size-[58%] text-white" fill="none" stroke="currentColor" stroke-width="14" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
        <circle cx="63" cy="36" r="20" />
        <path d="M63 56H22V90" />
      </svg>
    </span>
    <span class="font-extrabold leading-none" :class="size === 'lg' ? 'text-[1.75rem]' : 'text-[1.35rem]'" data-testid="shell-title">{{ t('app.name') }}</span>
  </component>
</template>
