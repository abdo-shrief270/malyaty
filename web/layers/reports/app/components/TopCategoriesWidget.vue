<script setup lang="ts">
// The dashboard widget `top_categories`: the five biggest of what was spent this month, and the others together.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const { data, failed, retry } = useReportWidget('top_categories')
const { today } = useExchangeRates()
const words = useReportWords({ period: computed(() => 'this-month' as const), today })
const links = useReportLinks()

const isEmpty = computed(() => !!data.value && !data.value.categories.length)
</script>

<template>
  <UiCard :title="t('reports.widgets.top_categories')" class="h-full outline-none" tabindex="-1" data-testid="top-categories">
    <template v-if="data && !isEmpty" #action>
      <NuxtLink :to="localePath('/app/reports')" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="all-categories">{{ t('reports.widgets.all') }}</NuxtLink>
    </template>
    <UiErrorState v-if="failed" :message="t('states.error')" @retry="retry" />
    <UiAsync v-else :pending="!data" :empty="isEmpty">
      <template #empty>
        <UiEmptyState :message="t('reports.widgets.empty_expense')" :action-label="can('transactions.create') ? t('reports.widgets.first') : undefined" :action-to="can('transactions.create') ? localePath('/app/transactions/new?type=expense') : undefined" />
      </template>
      <template v-if="data">
        <p class="text-caption wrap-anywhere text-muted" data-testid="top-total">{{ t('reports.widgets.total', { amount: words.money(data.total) }) }}</p>
        <UiList>
          <li v-for="entry in data.categories" :key="entry.category?.id ?? 'none'" class="py-2" :data-entry="entry.category?.id ?? 'none'">
            <CategoryShare :category="entry.category" :name="entry.category?.name ?? t('reports.by_category.none')" :amount="entry.amount" :share="entry.share" :to="links.entries({ type: 'expense', days: data.period, category: entry.category?.id ?? null })" thin />
          </li>
          <li v-if="data.rest" class="py-2" data-entry="rest">
            <CategoryShare :category="null" :name="t('reports.widgets.rest', { count: data.rest.count })" :amount="data.rest.amount" :share="data.rest.share" thin />
          </li>
        </UiList>
      </template>
    </UiAsync>
  </UiCard>
</template>
