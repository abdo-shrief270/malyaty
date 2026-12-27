<script setup lang="ts">
import type { Money } from '~/types/api'
import type { ReportCategory } from '../types/reports'

// One category of a report: its name, amount and share, with the share as a bar. With `to` all of it leads to the
// transactions behind the amount. `share` is null for what is only a part of the one above.
const props = withDefaults(defineProps<{ category: ReportCategory | null; name: string; amount: Money; share: number | null; to?: string; thin?: boolean }>(), { to: undefined, thin: false })

const { t, locale } = useI18n()
const shareText = computed(() => {
  if (props.share === null) return null
  return isTinyShare(props.share, props.amount.amount) ? t('reports.by_category.tiny', { share: formatShare(10, locale.value) }) : formatShare(props.share, locale.value)
})
</script>

<template>
  <div class="relative flex min-h-11 items-center gap-3 rounded-nav">
    <CategoryIcon :icon="category?.icon" :color="category?.color" :size="thin ? 'sm' : 'md'" />
    <div class="min-w-0 flex-1">
      <!-- A long amount goes under the name. -->
      <div class="flex flex-wrap items-baseline justify-between gap-x-4">
        <span class="min-w-24 flex-1 break-words text-ink" :class="thin ? 'text-body' : 'text-row'">
          <NuxtLink v-if="to" :to="to" class="after:absolute after:inset-0 after:rounded-nav hover:underline focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary" data-testid="entries-link"><bdi>{{ name }}</bdi></NuxtLink>
          <bdi v-else-if="category">{{ name }}</bdi>
          <!-- Words of the app, in its direction also when they begin with a name. -->
          <template v-else>{{ name }}</template>
          <UiStatus v-if="category?.is_archived" class="ms-2">{{ t('reports.by_category.archived') }}</UiStatus>
        </span>
        <UiMoney v-bind="amount" class="max-w-full flex-wrap [&>.ltr-run]:break-all" :class="thin ? 'text-body font-semibold' : 'text-amount'" />
      </div>
      <div v-if="shareText" class="flex items-center gap-3">
        <ShareBar :share="share!" :thin="thin" class="min-w-0 flex-1" />
        <span class="min-w-12 shrink-0 text-end sm:min-w-22 text-caption text-muted tabular-nums" data-testid="share">{{ shareText }}</span>
      </div>
    </div>
  </div>
</template>
