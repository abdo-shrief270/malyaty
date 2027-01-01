import { Handshake } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ handshake: Handshake })
  registerNav({ people: { label: 'people.title' } })
  registerWidgets({ people_balances: defineAsyncComponent(() => import('../components/PeopleWidget.vue')) })
  registerQuickActions({ 'loan.create': { label: 'people.lend.open', icon: 'handshake', to: '/app/people/lend' } })
})
