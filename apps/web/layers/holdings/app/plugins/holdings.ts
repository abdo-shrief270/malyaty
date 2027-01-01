import { Car, Gem, HeartHandshake, House, Package, Pencil, Wrench } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ car: Car, gem: Gem, 'heart-handshake': HeartHandshake, house: House, package: Package, pencil: Pencil, wrench: Wrench })
  registerNav({ holdings: { label: 'worth.title' } })
  registerWidgets({ net_worth: defineAsyncComponent(() => import('../components/NetWorthWidget.vue')) })
})
