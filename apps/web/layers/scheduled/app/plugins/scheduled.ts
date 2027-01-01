import { CalendarClock } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ 'calendar-clock': CalendarClock })
  registerNav({ scheduled: { label: 'scheduled.title' } })
  registerWidgets({ upcoming: defineAsyncComponent(() => import('../components/UpcomingWidget.vue')) })
  registerWidgetLooks({ upcoming: { place: 30 } })
})
