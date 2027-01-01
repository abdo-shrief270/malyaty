<script setup lang="ts">
import type { ForecastMovement } from '../types/forecast'

// Income that is due and that nobody confirmed, such as the salary on payday. It is not in the number beside it, and says so. The way
// to it is the page of what repeats, where it is confirmed.
defineProps<{ movements: readonly ForecastMovement[] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const { money } = useWorkText()
const { day } = useForecastText()
const { nameOf, pathOf } = useForecastLinks()

const textOf = (movement: ForecastMovement): string =>
  t(movement.planned_on < movement.on ? 'forecast.waiting.late' : 'forecast.waiting.today', { title: isolate(nameOf(movement)), amount: money(movement.amount), day: day(movement.planned_on, 'long') })
const linkOf = (movement: ForecastMovement): string | null => (movement.scheduled_item_id && can('scheduled.view') ? localePath(`/app/scheduled/${movement.scheduled_item_id}`) : pathOf(movement))
</script>

<template>
  <ul v-if="movements.length" class="text-body text-ink" data-testid="waiting-income">
    <li v-for="movement in movements" :key="`${movement.record.type} ${movement.record.id}`" class="flex flex-wrap items-center gap-x-3">
      <span>{{ textOf(movement) }}</span>
      <NuxtLink v-if="linkOf(movement)" :to="linkOf(movement)!" class="inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong">{{ t('forecast.waiting.open') }}</NuxtLink>
    </li>
  </ul>
</template>
