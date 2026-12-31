import { Lock, Smartphone } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ lock: Lock, smartphone: Smartphone })
  registerNav({ accounts: { label: 'accounts.title' } })
  registerWidgets({ account_balances: defineAsyncComponent(() => import('../components/AccountBalancesWidget.vue')) })
  registerFirstStep('/app/accounts/start')
  registerStateReset(useAccountsReset())
})
