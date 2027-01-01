import { Archive, Car, Droplet, Fuel, IdCard, Package, Pencil, Wrench } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ archive: Archive, car: Car, droplet: Droplet, fuel: Fuel, 'id-card': IdCard, package: Package, pencil: Pencil, wrench: Wrench })
  registerNav({ cost_centers: { label: 'cost_centers.nav' } })
  registerWidgets({ asset_reminders: defineAsyncComponent(() => import('../components/AssetRemindersWidget.vue')) })
  registerQuickActions({ 'asset_log.create': { label: 'cost_centers.log.action', icon: 'fuel', to: '/app/assets?log=1' } })
})
