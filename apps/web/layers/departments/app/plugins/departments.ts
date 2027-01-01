import { Network } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ network: Network })
  registerNav({ departments: { label: 'departments.title' } })
})
