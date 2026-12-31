import { Split } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ split: Split })
  registerNav({ shared_expenses: { label: 'splits.title' } })
  registerQuickActions({ 'shared_expense.create': { label: 'splits.add', icon: 'split', to: '/app/shared-expenses/new' } })
})
