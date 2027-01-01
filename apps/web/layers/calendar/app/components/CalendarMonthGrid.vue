<script setup lang="ts">
import type { CalendarDay, CalendarEntry } from '../types/calendar'

// A month as weeks from Saturday to Friday. A day with something in it is a button: on a wide screen with the first entries
// in it, on a phone with a dot for each of them.
const props = defineProps<{ month: string; today: string; days: CalendarDay[]; selected: string | null }>()
defineEmits<{ open: [day: string] }>()

const SHOWN = 2

const { t, locale } = useI18n()
const { counted } = useWorkText()
const { nameOf } = useForecastLinks()

const weeks = computed(() => calendarWeeks(props.month))
const byDay = computed(() => new Map(props.days.map((day) => [day.on, day])))
const names = computed(() => {
  const name = (length: 'long' | 'short' | 'narrow', day: string) => new Intl.DateTimeFormat(intlLocale(locale.value), { weekday: length, timeZone: 'UTC' }).format(new Date(`${day}T00:00:00Z`))
  return weeks.value[0]!.map(({ day }) => ({ day, long: name('long', day), short: name('short', day), letter: locale.value.startsWith('ar') ? name('narrow', day) : name('short', day).slice(0, 2) }))
})
const number = (day: string): string => String(Number(day.slice(8)))
const label = (day: CalendarDay): string => `${day.on === props.today ? `${t('forecast.when.today')}, ` : ''}${forecastWeekday(day.on, locale.value)}: ${counted('calendar.entries', day.entries.length + day.more)}`
const isLate = (entry: CalendarEntry): boolean => !entry.is_done && entry.planned_on < entry.on
const figure = ({ amount, direction }: CalendarEntry): string => {
  const { number: digits, currency } = moneyParts(amount.amount, amount.currency, locale.value)
  return `${direction === 'in' ? '+' : ''}${digits}${amount.currency === base.value ? '' : ` ${currency}`}`
}
/** What most of them are in is not said each time. */
const { capabilities } = useCapabilities()
const base = computed(() => capabilities.value?.workspace.base_currency)
const chip = (entry: CalendarEntry): string => (entry.is_done ? 'bg-surface text-muted' : entry.direction === 'in' ? 'bg-positive/15 text-positive' : 'bg-primary-soft text-primary-strong')
const dot = (entry: CalendarEntry): string => (entry.is_done ? 'bg-muted/60' : entry.direction === 'in' ? 'bg-positive' : 'bg-primary')
</script>

<template>
  <section class="rounded-card bg-surface p-3 sm:p-[18px]" :aria-label="budgetMonthName(month, locale)" data-testid="month-grid">
    <table class="w-full table-fixed border-separate border-spacing-[3px] md:border-spacing-1.5">
      <thead>
        <tr>
          <th v-for="name in names" :key="name.day" scope="col" :abbr="name.long" class="pb-1 text-center text-caption text-muted md:px-1.5 md:text-start">
            <span class="sr-only">{{ name.long }}</span>
            <span aria-hidden="true" class="md:hidden">{{ name.letter }}</span>
            <span aria-hidden="true" class="hidden md:inline">{{ name.short }}</span>
          </th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="week in weeks" :key="week[0]!.day">
          <td v-for="{ day, isInside } in week" :key="day" class="h-12 p-0 align-top md:h-[92px]" :aria-current="day === today ? 'date' : undefined">
            <component
              :is="isInside && byDay.has(day) ? 'button' : 'div'"
              :type="isInside && byDay.has(day) ? 'button' : undefined"
              class="flex size-full min-h-12 min-w-0 flex-col items-center gap-1 rounded-nav p-1 text-start md:items-stretch md:p-[7px]"
              :class="[isInside ? 'bg-ground' : '', isInside && byDay.has(day) ? 'hover:bg-line' : '', selected === day ? 'max-md:outline-2 max-md:outline-primary' : '']"
              :aria-label="isInside && byDay.has(day) ? label(byDay.get(day)!) : undefined"
              :aria-pressed="isInside && byDay.has(day) && selected ? selected === day : undefined"
              :data-day="isInside ? day : undefined"
              @click="isInside && byDay.has(day) && $emit('open', day)"
            >
              <span class="inline-flex size-[26px] shrink-0 items-center justify-center rounded-full text-caption" :class="day === today && isInside ? 'bg-primary font-bold text-white' : isInside ? 'text-ink' : 'text-muted'">{{ number(day) }}</span>
              <template v-if="isInside && byDay.has(day)">
                <span class="flex gap-[3px] md:hidden" aria-hidden="true">
                  <span v-for="(entry, index) in byDay.get(day)!.entries.slice(0, 3)" :key="index" class="size-1.5 rounded-full" :class="dot(entry)" />
                </span>
                <span class="hidden min-w-0 flex-col gap-1 md:flex">
                  <span v-for="(entry, index) in byDay.get(day)!.entries.slice(0, SHOWN)" :key="index" class="block min-w-0 rounded-[9px] px-2 py-1 text-nav leading-[1.35]!" :class="chip(entry)" :data-done="entry.is_done || undefined">
                    <span class="flex min-w-0 items-center gap-1"><UiIcon v-if="entry.is_done" name="check" :size="13" /><bdi class="truncate">{{ nameOf(entry) }}</bdi></span>
                    <span class="flex flex-wrap gap-x-1.5"><span class="ltr-run tabular-nums">{{ figure(entry) }}</span><span v-if="isLate(entry)" class="text-attention">{{ t('calendar.late') }}</span></span>
                  </span>
                  <span v-if="byDay.get(day)!.entries.length + byDay.get(day)!.more > SHOWN" class="px-2 text-nav font-normal! text-muted">{{ t('calendar.more', { count: byDay.get(day)!.entries.length + byDay.get(day)!.more - SHOWN }) }}</span>
                </span>
              </template>
            </component>
          </td>
        </tr>
      </tbody>
    </table>
  </section>
</template>
