import { ChevronLeft, ChevronRight, Clock, FilePlus } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ clock: Clock, 'file-plus': FilePlus, 'chevron-left': ChevronLeft, 'chevron-right': ChevronRight })
  registerNav({ time: { label: 'time.title' } })
  registerWidgets({ time_week: defineAsyncComponent(() => import('../components/TimeWeekWidget.vue')) })
  registerQuickActions({ 'time.create': { label: 'time.quick', icon: 'clock', to: '/app/time' } })
})
