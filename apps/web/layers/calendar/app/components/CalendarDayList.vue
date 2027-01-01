<script setup lang="ts">
import type { CalendarDay } from '../types/calendar'

// What is in some days, with the way to each. Of a day with many the API has the first five; the rest of one that has passed is
// in the transactions.
const props = defineProps<{ days: CalendarDay[]; today: string; one?: boolean }>()

const { t } = useI18n()
const { can } = useCapabilities()
const localePath = useLocalePath()
const entries = computed(() => props.days.flatMap((day) => day.entries))
const cut = computed(() => props.days.filter((day) => day.more))
const pathOf = (day: string): string | null => (day <= props.today && can('transactions.view') ? localePath({ path: '/app/transactions', query: { from: day, to: day } }) : null)
const { day: nameOf } = useForecastText()
</script>

<template>
  <div>
    <UiList>
      <ForecastMovementRow v-for="entry in entries" :key="`${entry.record.type} ${entry.record.id} ${entry.on} ${entry.planned_on}`" :movement="entry" :when="one ? 'none' : 'weekday'" />
    </UiList>
    <p v-for="day in cut" :key="day.on" class="flex flex-wrap items-center gap-x-3 pt-2 text-caption text-muted" data-testid="day-more">
      {{ one ? t('calendar.day_more', { count: day.more }) : `${nameOf(day.on)}: ${t('calendar.more', { count: day.more })}` }}
      <NuxtLink v-if="pathOf(day.on)" :to="pathOf(day.on)!" class="inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong">{{ t('calendar.day_see') }}</NuxtLink>
    </p>
  </div>
</template>
