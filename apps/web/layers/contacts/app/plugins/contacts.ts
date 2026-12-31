import { ArrowLeft, HandCoins, Mail, Phone, SlidersHorizontal } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ 'arrow-left': ArrowLeft, 'hand-coins': HandCoins, mail: Mail, phone: Phone, filter: SlidersHorizontal })
  // The API sends each to who may open it: a role can have one without the other.
  registerNav({ contacts: { label: 'contacts.title' }, dues: { label: 'dues.title' } })
  const DuesWidget = defineAsyncComponent(() => import('../components/DuesWidget.vue'))
  registerWidgets({ dues_receivable: DuesWidget, dues_payable: DuesWidget })
  registerQuickActions({ 'dues.receivable': { label: 'dues.quick.receivable', icon: 'hand-coins', to: '/app/dues/new?direction=receivable' } })
  registerStateReset(useContactFiltersReset())
})
