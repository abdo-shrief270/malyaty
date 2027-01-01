<script setup lang="ts">
import type { BudgetSpentCategory } from '../types/budgets'

// Categories with what was spent in each, where they have no place in the plan yet.
defineProps<{ categories: BudgetSpentCategory[]; days: { from: string; to: string } }>()

const { t } = useI18n()
const links = useBudgetLinks()
</script>

<template>
  <ul class="divide-y divide-line">
    <li v-for="{ category, spent } in categories" :key="category?.id ?? 'none'" class="relative flex min-h-14 flex-wrap items-center gap-x-3 py-2" :data-spent="category?.id ?? 'none'">
      <CategoryIcon :icon="category?.icon" :color="category?.color" size="sm" />
      <span class="min-w-0 flex-1 text-body font-semibold break-words text-ink">
        <NuxtLink v-if="links.spent({ category: category?.id ?? null }, days)" :to="links.spent({ category: category?.id ?? null }, days)!" class="after:absolute after:inset-0 after:rounded-nav hover:text-primary focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ category?.name ?? t('budgets.no_category') }}</bdi></NuxtLink>
        <bdi v-else>{{ category?.name ?? t('budgets.no_category') }}</bdi>
      </span>
      <UiMoney v-bind="spent" class="text-body font-semibold text-ink" />
    </li>
  </ul>
</template>
