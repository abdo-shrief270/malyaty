<script setup lang="ts">
import type { AccountType } from '../types/accounts'

// The icon of an account's type on a round ground. It is decoration: put the name beside it.
withDefaults(defineProps<{ type: AccountType; size?: 'sm' | 'md' }>(), { size: 'md' })
</script>

<template>
  <span class="inline-flex shrink-0 items-center justify-center rounded-full text-primary-strong" :class="size === 'sm' ? 'size-6' : 'size-11 bg-primary-soft'" aria-hidden="true" :data-account-type="type">
    <UiIcon :name="accountIcon(type)" :size="22" />
  </span>
</template>
