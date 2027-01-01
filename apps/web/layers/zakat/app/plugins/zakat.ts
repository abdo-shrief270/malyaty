import { HeartHandshake, Pencil } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ 'heart-handshake': HeartHandshake, pencil: Pencil })
  registerNav({ zakat: { label: 'zakat.title' } })
})
