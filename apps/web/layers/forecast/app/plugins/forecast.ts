import { CalendarClock, CreditCard, Handshake, House, Plug, Target, Users } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ 'calendar-clock': CalendarClock, 'credit-card': CreditCard, handshake: Handshake, house: House, plug: Plug, target: Target, users: Users })
  registerNav({ forecast: { label: 'forecast.title' } })
  registerWidgets({
    safe_to_spend: defineAsyncComponent(() => import('../components/SafeToSpendWidget.vue')),
    forecast_chart: defineAsyncComponent(() => import('../components/ForecastChartWidget.vue')),
  })
  registerWidgetLooks({
    safe_to_spend: { hero: true, tile: defineAsyncComponent(() => import('../components/ForecastToPayTile.vue')) },
    forecast_chart: { place: 31 },
  })
  registerStateReset(useSafeToSpendReset())
})
