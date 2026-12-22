import { ArrowDown, ArrowUp } from '@lucide/vue'
import { categoryIcons } from '../utils/category-icons'

// The API sends no navigation entry for categories: they are a section of the settings.
export default defineNuxtPlugin(() => {
  registerIcons({ ...categoryIcons, 'arrow-up': ArrowUp, 'arrow-down': ArrowDown })
  registerSettingsSections([
    { key: 'categories', group: 'workspace', label: 'categories.section', to: '/app/settings/categories', permission: 'categories.view', order: 70 },
  ])
  registerStateReset(useCategoriesReset())
})
