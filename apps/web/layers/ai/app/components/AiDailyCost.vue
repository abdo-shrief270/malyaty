<script setup lang="ts">
import type { AdminAiDay } from '../types/ai'

// What Claude cost each day of a month, from left to right in both languages (docs/06 section 5). Every day of the month has
// its place, also those to come. The dearest day carries its number; the others say theirs to the pointer, and the list under
// the chart has them all, for a screen reader and a phone too.
const props = defineProps<{ month: string; days: AdminAiDay[] }>()

const { t, locale } = useI18n()

const most = computed(() => Math.max(0, ...props.days.map((day) => day.cost_micros)))
const ticks = computed(() => costTicks(most.value))
const top = computed(() => ticks.value.at(-1)!)
const dearest = computed(() => (most.value ? props.days.findLast((day) => day.cost_micros === most.value)?.date : undefined))
const nameOf = (date: string): string => formatAiDay(date, locale.value, { day: 'numeric', month: locale.value === 'ar' ? 'long' : 'short' })

const bars = computed(() => {
  const count = daysOfMonth(props.month)
  const byDate = new Map(props.days.map((day) => [day.date, day]))
  return Array.from({ length: count }, (_, index) => {
    const date = `${props.month}-${String(index + 1).padStart(2, '0')}`
    const day = byDate.get(date)
    const cost = day?.cost_micros ?? 0
    return {
      date,
      // The smallest amount is still something.
      height: cost ? Math.max((cost / top.value) * 100, 0.8) : 0,
      cost: formatMicros(cost),
      title: day ? t('claude.admin.days.one', { date: nameOf(date), cost: formatMicros(cost), calls: formatCount(day.calls, locale.value) }) : undefined,
      // A number at the edge of the chart stays inside it.
      side: index < 3 ? 'start-0' : index > count - 4 ? 'end-0' : 'left-1/2 -translate-x-1/2',
    }
  })
})
const marks = computed(() => [bars.value[0]!, bars.value[Math.floor(bars.value.length / 2)]!, bars.value.at(-1)!].map((bar) => nameOf(bar.date)))
</script>

<template>
  <figure data-testid="daily-cost">
    <div dir="ltr" class="flex gap-2.5 pt-5" aria-hidden="true">
      <div class="relative h-48 w-11 shrink-0 text-end text-nav text-muted tabular-nums">
        <span v-for="tick in ticks" :key="tick" class="absolute end-0 translate-y-1/2" :style="{ bottom: `${(tick / top) * 100}%` }">${{ plainMicros(tick) }}</span>
      </div>
      <div class="min-w-0 flex-1">
        <div class="relative h-48">
          <div v-for="tick in ticks" :key="tick" class="absolute inset-x-0 border-t border-line" :style="{ bottom: `${(tick / top) * 100}%` }" />
          <div class="absolute inset-0 flex items-end">
            <div v-for="bar in bars" :key="bar.date" class="group relative flex h-full flex-1 items-end justify-center px-px" :title="bar.title">
              <div v-if="bar.height" class="relative w-[70%] max-w-6 rounded-t-[4px] bg-primary group-hover:bg-primary-strong" :style="{ height: `${bar.height}%` }" :data-day="bar.date">
                <span v-if="bar.date === dearest" class="absolute bottom-full pb-0.5 text-nav font-bold whitespace-nowrap text-ink tabular-nums" :class="bar.side" data-testid="dearest-day">{{ bar.cost }}</span>
              </div>
            </div>
          </div>
        </div>
        <div class="mt-1.5 flex justify-between text-nav text-muted"><bdi v-for="mark in marks" :key="mark">{{ mark }}</bdi></div>
      </div>
    </div>
    <figcaption>
      <details class="group mt-2 text-caption">
        <summary class="inline-flex min-h-11 cursor-pointer list-none items-center gap-1 rounded-nav font-semibold text-muted hover:text-ink lg:min-h-8">
          {{ t('claude.admin.days.list') }}
          <UiIcon name="chevron-down" :size="16" class="transition-transform group-open:rotate-180 motion-reduce:transition-none" />
        </summary>
        <table class="mt-1 w-full max-w-md text-body" data-testid="daily-list">
          <thead>
            <tr class="text-caption text-muted">
              <th scope="col" class="py-1 text-start font-semibold">{{ t('claude.admin.days.day') }}</th>
              <th scope="col" class="py-1 text-end font-semibold">{{ t('claude.admin.cost') }}</th>
              <th scope="col" class="py-1 text-end font-semibold">{{ t('claude.admin.days.requests') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="day in days" :key="day.date" class="border-t border-line">
              <th scope="row" class="py-1 text-start font-normal">{{ nameOf(day.date) }}</th>
              <td class="py-1 text-end tabular-nums"><span class="ltr-run">{{ formatMicros(day.cost_micros) }}</span></td>
              <td class="py-1 text-end tabular-nums">{{ formatCount(day.calls, locale) }}</td>
            </tr>
          </tbody>
        </table>
      </details>
    </figcaption>
  </figure>
</template>
