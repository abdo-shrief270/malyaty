import { ChartPie, ChevronLeft, ChevronRight, Coffee, House, MailOpen, Pencil } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ 'chart-pie': ChartPie, 'chevron-left': ChevronLeft, 'chevron-right': ChevronRight, coffee: Coffee, house: House, 'mail-open': MailOpen, pencil: Pencil })
  registerNav({ budgets: { label: 'budgets.title' } })
  registerWidgets({ budgets: defineAsyncComponent(() => import('../components/BudgetsWidget.vue')) })
})
