import { ArrowLeft, HandCoins, Mail, Phone, SlidersHorizontal } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ 'arrow-left': ArrowLeft, 'hand-coins': HandCoins, mail: Mail, phone: Phone, filter: SlidersHorizontal })
  // The API sends each to who may open it: a role can have one without the other.
  registerNav({ contacts: { label: 'contacts.title' }, dues: { label: 'dues.title' } })
  registerStateReset(useContactFiltersReset())
})
