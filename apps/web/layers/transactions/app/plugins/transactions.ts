import { ListChecks, Split, Star } from '@lucide/vue'

// Path and icon of the navigation entry, and which quick actions and widgets there are, come from the API.
export default defineNuxtPlugin(() => {
  registerIcons({ 'list-checks': ListChecks, split: Split, star: Star })
  registerNav({ transactions: { label: 'transactions.title' } })
  registerWidgets({ recent_transactions: defineAsyncComponent(() => import('../components/RecentTransactionsWidget.vue')) })
  registerQuickActions(
    Object.fromEntries(transactionTypes.map((type) => [`transaction.${type}`, { label: `transactions.types.${type}`, icon: transactionIcons[type], to: `/app/transactions/new?type=${type}` }])),
  )
  registerStateReset(useTransactionListReset())
})
