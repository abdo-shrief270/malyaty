<script setup lang="ts">
import type { Money } from '~/types/api'

// One line of what is owned or owed: an icon, its name, a word about it, and the amount. With `to` all of it leads there.
//
//   other   the amount in the currency of the workspace, when it is another
withDefaults(defineProps<{ icon: string; name: string; about?: string; amount: Money | null; other?: Money | null; to?: string; isPrivate?: boolean }>(), { about: undefined, other: undefined, to: undefined, isPrivate: false })

const { t } = useI18n()
</script>

<template>
  <!-- On a phone a large amount goes under the name when there is no room beside it. -->
  <UiListRow class="relative gap-x-3.5! [&>:last-child]:ms-auto [&>:nth-child(2)]:min-w-32">
    <template #start><span class="inline-flex size-10 items-center justify-center rounded-full bg-ground text-primary-strong" aria-hidden="true"><UiIcon :name="icon" :size="20" /></span></template>
    <template #title>
      <NuxtLink v-if="to" :to="to" class="after:absolute after:inset-0 after:rounded-nav hover:text-primary-strong focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ name }}</bdi></NuxtLink>
      <bdi v-else>{{ name }}</bdi>
      <span v-if="isPrivate" class="ms-1.5 inline-flex align-middle text-muted"><UiIcon name="lock" :size="16" /><span class="sr-only">{{ t('worth.private') }}</span></span>
    </template>
    <template v-if="about" #caption>{{ about }}</template>
    <template #end>
      <span class="flex flex-col items-end">
        <UiMoney v-if="amount" v-bind="amount" class="text-amount" />
        <span v-else class="text-caption text-muted">{{ t('worth.no_worth') }}</span>
        <span v-if="other && amount && other.currency !== amount.currency" class="text-caption text-muted">{{ t('worth.about_in') }} <UiMoney v-bind="other" /></span>
      </span>
    </template>
  </UiListRow>
</template>
