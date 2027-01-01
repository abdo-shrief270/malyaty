import { ArrowLeft, CalendarDays, CalendarPlus, ChevronLeft, ChevronRight, Copy } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ 'arrow-left': ArrowLeft, 'calendar-days': CalendarDays, 'calendar-plus': CalendarPlus, 'chevron-left': ChevronLeft, 'chevron-right': ChevronRight, copy: Copy })
  registerNav({ calendar: { label: 'calendar.title' } })
})
