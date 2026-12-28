<script setup lang="ts">
import type { Money } from '~/types/api'

// An amount of a report. With `to` it leads to the transactions it is made of; `label` then says what it is, since a link
// is also read on its own.
defineProps<{ money: Money; plus?: boolean; to?: string; label?: string }>()
</script>

<template>
  <NuxtLink v-if="to && money.amount" :to="to" :aria-label="label" class="inline-flex min-h-11 max-w-full items-center rounded-nav underline decoration-muted/50 underline-offset-4 hover:decoration-current" data-testid="entries-link">
    <UiMoney v-bind="money" :plus="plus" class="max-w-full flex-wrap [&>.ltr-run]:break-all" />
  </NuxtLink>
  <UiMoney v-else v-bind="money" :plus="plus" class="max-w-full flex-wrap [&>.ltr-run]:break-all" />
</template>
