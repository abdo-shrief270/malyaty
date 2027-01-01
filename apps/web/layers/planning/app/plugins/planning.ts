import { Flag, Pencil } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ flag: Flag, pencil: Pencil })
  registerNav({ debts: { label: 'debts.title' } })
})
