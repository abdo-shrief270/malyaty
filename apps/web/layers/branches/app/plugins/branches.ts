import { Ellipsis, Store } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ ellipsis: Ellipsis, store: Store })
  registerNav({ branches: { label: 'branches.title' } })
})
