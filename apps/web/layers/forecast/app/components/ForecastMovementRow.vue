<script setup lang="ts">
import type { ForecastMovement } from '../types/forecast'

// Something that comes in or goes out on a day, with a way to its own page where there is one.
//
//   movement   of GET /safe-to-spend, or an entry of the calendar, which can be done already
//   #actions   buttons at its end
//   when       `day` names the day and how far away it is; `none` is for a list of one day
const props = withDefaults(
  defineProps<{ movement: Omit<ForecastMovement, 'group' | 'worth'> & { group: ForecastMovement['group'] | null; worth: ForecastMovement['worth']; is_done?: boolean }; when?: 'day' | 'weekday' | 'none' }>(),
  { when: 'day' },
)

const { t, locale } = useI18n()
const { dayAndWhen, day } = useForecastText()
const { nameOf, iconOf, pathOf } = useForecastLinks()

const path = computed(() => pathOf(props.movement))
const isLate = computed(() => !props.movement.is_done && props.movement.planned_on < props.movement.on)
const isIn = computed(() => props.movement.direction === 'in')
const caption = computed(() => {
  const { on, planned_on: planned, contact } = props.movement
  const date = isLate.value ? t('forecast.movement.was_due', { day: day(planned) }) : props.when === 'day' ? dayAndWhen(on) : props.when === 'weekday' ? forecastWeekday(on, locale.value) : null
  return [date, contact && contact.name !== nameOf(props.movement) ? isolate(contact.name) : null].filter(Boolean).join(' · ')
})
</script>

<template>
  <!-- On a phone the buttons have a line with the amount, which stays at the end like that of the other rows. -->
  <UiListRow class="relative" :class="{ 'max-sm:[&>:last-child]:basis-full max-sm:[&>:last-child]:flex-row-reverse max-sm:[&>:last-child]:justify-between max-sm:[&>:last-child]:ps-14': $slots.actions }" :data-movement="movement.record.id" :data-done="movement.is_done || undefined">
    <template #start>
      <span class="inline-flex size-10 items-center justify-center rounded-full bg-quiet" :class="movement.is_done ? 'text-muted' : 'text-primary-strong'"><UiIcon :name="movement.is_done ? 'check' : iconOf(movement)" :size="19" /></span>
    </template>
    <template #title>
      <NuxtLink v-if="path" :to="path" class="after:absolute after:inset-0 after:rounded-nav focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ nameOf(movement) }}</bdi></NuxtLink>
      <bdi v-else>{{ nameOf(movement) }}</bdi>
    </template>
    <template #caption>
      <span v-if="caption">{{ caption }}</span>
      <span class="flex flex-wrap gap-x-3">
        <UiStatus v-if="movement.is_done" kind="positive">{{ t(`forecast.movement.done.${movement.direction}`) }}</UiStatus>
        <UiStatus v-else-if="isLate" kind="attention" data-testid="movement-late">{{ t('forecast.movement.late') }}</UiStatus>
      </span>
      <!-- Never said of what is recorded: that is in the balance. -->
      <span v-if="!movement.counts && !movement.is_done" class="block" data-testid="movement-aside">{{ t(movement.worth ? 'forecast.movement.aside' : 'forecast.movement.no_rate') }}</span>
    </template>
    <template #end>
      <span class="flex items-baseline gap-1.5">
        <span v-if="movement.is_estimate && !movement.is_done" class="text-caption text-muted">{{ t('forecast.about') }}</span>
        <UiMoney v-bind="movement.amount" :plus="isIn" class="wrap-anywhere text-amount" :class="movement.is_done ? 'text-muted!' : isIn ? '' : 'text-ink'" />
      </span>
      <!-- Above the link of the row. -->
      <span v-if="$slots.actions" class="relative z-10 flex flex-wrap gap-2"><slot name="actions" /></span>
    </template>
  </UiListRow>
</template>
