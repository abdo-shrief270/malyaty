<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import type { ReportView } from '../types/reports'
import type { ReportFilters } from '../composables/useReportFilters'

// The three views. Each is an address of its own, with the period and the filters that are chosen.
const props = defineProps<{ of: ReportFilters }>()

const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()

const tabs = computed(() =>
  (['by-category', 'trend', 'cash-flow'] as const satisfies readonly ReportView[]).map((view) => ({
    view,
    label: t(`reports.views.${view === 'trend' && props.of.interval.value === 'week' ? 'trend_week' : view}`),
    to: localePath({ path: '/app/reports', query: { ...route.query, view: view === 'by-category' ? undefined : view } } as RouteLocationRaw),
    active: props.of.view.value === view,
  })),
)
</script>

<template>
  <nav :aria-label="t('reports.views.label')" class="border-b border-line">
    <ul class="flex flex-wrap gap-x-5">
      <li v-for="tab in tabs" :key="tab.view">
        <NuxtLink
          :to="tab.to"
          class="-mb-px inline-flex min-h-11 items-center border-b-2 text-body"
          :class="tab.active ? 'border-primary font-bold text-primary' : 'border-transparent font-medium text-muted hover:text-ink'"
          :aria-current="tab.active ? 'page' : undefined"
          :data-testid="`tab-${tab.view}`"
        >
          {{ tab.label }}
        </NuxtLink>
      </li>
    </ul>
  </nav>
</template>
