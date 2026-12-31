import { ChartPie } from '@lucide/vue'

// Path and icon of the navigation entry, and which widgets there are, come from the API.
export default defineNuxtPlugin(() => {
  registerIcons({ 'chart-pie': ChartPie })
  registerNav({ reports: { label: 'reports.title' } })
  registerWidgets({
    month_summary: defineAsyncComponent(() => import('../components/MonthSummaryWidget.vue')),
    top_categories: defineAsyncComponent(() => import('../components/TopCategoriesWidget.vue')),
  })
  registerStateReset(useReportWidgetsReset())
})
