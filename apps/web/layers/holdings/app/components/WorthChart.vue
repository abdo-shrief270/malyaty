<script setup lang="ts">
import type { Money } from '~/types/api'
import { nearestWorthPoint, worthChartShape, worthTickScale } from '../utils/worth-chart'

// What something is worth over time: one line, from left to right in both languages (docs/06 section 5). The pointer, a finger and the
// arrow keys go from point to point and say its day and amount. The same numbers stand in a table or a list beside it.
//
//   points   the earliest first, at least two
//   label    what it shows, for a screen reader
//   lines    what else is said of the point somebody looks at
//   plain    only the line, as decoration beside the number it ends in
export interface WorthPoint {
  on: string
  amount: number
}
const props = withDefaults(defineProps<{ points: WorthPoint[]; currency: string; label: string; lines?: (index: number) => { text: string; amount: Money }[]; plain?: boolean }>(), { lines: undefined, plain: false })

const { t, locale } = useI18n()
const { today } = useExchangeRates()
const { monthOf, day } = useHoldingText()

const shape = computed(() => worthChartShape(props.points, 10 ** currencyExponent(props.currency)))
const path = computed(() => shape.value.places.map(({ x, y }) => `${x.toFixed(3)},${y.toFixed(3)}`).join(' '))
const area = computed(() => `${shape.value.places[0]!.x},${shape.value.floor} ${path.value} ${shape.value.places.at(-1)!.x},${shape.value.floor}`)
const scale = computed(() => worthTickScale(shape.value.ticks))
const written = new Intl.NumberFormat('en-US', { maximumFractionDigits: 2 })
const ticks = computed(() => shape.value.ticks.map(({ y, value }) => ({ y, text: written.format(value / scale.value.by) + scale.value.mark })))

const last = computed(() => props.points.length - 1)
/** Where the last amount stands clear of the line: above it when that came from below, else under it. */
const lastPlace = computed(() => {
  const [before, end] = shape.value.places.slice(-2)
  return end!.y > before!.y ? { top: `calc(${end!.y}% + 10px)` } : { bottom: `calc(${100 - end!.y}% + 12px)` }
})
const endsToday = computed(() => props.points[last.value]!.on >= today.value)
const amountOf = (index: number): string => formatMoney(props.points[index]!.amount, props.currency, locale.value)
const numberOf = (index: number): string => {
  const { sign, number } = moneyParts(props.points[index]!.amount, props.currency, locale.value)
  return sign + number
}
/** The first day, one in the middle and the last. */
const days = computed(() => {
  const middle = Math.round(last.value / 2)
  const isYear = props.points[0]!.on.slice(0, 4) !== props.points[last.value]!.on.slice(0, 4)
  return [
    { key: 'first', at: 0, text: monthOf(props.points[0]!.on) },
    ...(last.value > 3 ? [{ key: 'middle', at: shape.value.places[middle]!.x, text: monthOf(props.points[middle]!.on, !isYear) }] : []),
    { key: 'last', at: 100, text: endsToday.value ? t('worth.chart.now') : monthOf(props.points[last.value]!.on) },
  ]
})

// --- the point somebody looks at --------------------------------------------------------------------------------------------
const at = ref<number | null>(null)
const plot = useTemplateRef<HTMLElement>('plot')
watch(() => props.points, () => (at.value = null))
const shown = computed(() => (at.value === null ? null : { ...shape.value.places[at.value]!, day: day(props.points[at.value]!.on), amount: amountOf(at.value), lines: props.lines?.(at.value) ?? [] }))

function point(event: PointerEvent): void {
  const box = plot.value!.getBoundingClientRect()
  if (box.width) at.value = nearestWorthPoint(shape.value.places, ((event.clientX - box.left) / box.width) * 100)
}
function leave(event: PointerEvent): void {
  // A finger that is lifted leaves the day it pointed at on screen.
  if (event.pointerType === 'mouse') at.value = null
}
// Time goes to the right in both languages, and so do the keys.
function onKey(event: KeyboardEvent): void {
  const now = at.value ?? last.value
  const next = { ArrowRight: now + 1, ArrowUp: now + 1, ArrowLeft: now - 1, ArrowDown: now - 1, Home: 0, End: last.value }[event.key]
  if (event.key === 'Escape') at.value = null
  if (next === undefined) return
  event.preventDefault()
  at.value = Math.min(last.value, Math.max(0, next))
}
const spoken = computed(() => {
  const index = at.value ?? last.value
  return t('worth.chart.point', { date: day(props.points[index]!.on), amount: amountOf(index) })
})
</script>

<template>
  <div v-if="plain" dir="ltr" aria-hidden="true" class="h-16" data-testid="worth-line">
    <svg class="block size-full overflow-visible" viewBox="0 0 100 100" preserveAspectRatio="none">
      <polygon :points="area" class="fill-primary-soft" />
      <polyline :points="path" fill="none" class="stroke-primary" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke" />
    </svg>
  </div>
  <figure v-else data-testid="worth-chart">
    <figcaption class="mb-2 text-end text-caption text-muted" data-testid="worth-chart-unit">{{ t(`worth.chart.${scale.name}`, { currency: currencyLabel(currency, locale) }) }}</figcaption>
    <div dir="ltr" class="flex h-56 gap-2 lg:h-64">
      <div class="relative w-11 shrink-0" aria-hidden="true">
        <span v-for="tick in ticks" :key="tick.y" class="absolute end-0 -translate-y-1/2 text-nav font-normal whitespace-nowrap tabular-nums text-muted" :style="{ top: `${tick.y}%` }">{{ tick.text }}</span>
      </div>
      <div
        ref="plot"
        class="relative min-w-0 flex-1 touch-pan-y rounded-nav"
        role="slider"
        tabindex="0"
        aria-orientation="horizontal"
        aria-valuemin="1"
        :aria-valuemax="points.length"
        :aria-valuenow="(at ?? last) + 1"
        :aria-valuetext="spoken"
        :aria-label="label"
        data-testid="worth-plot"
        @pointermove="point"
        @pointerdown="point"
        @pointerleave="leave"
        @keydown="onKey"
        @blur="at = null"
      >
        <svg class="pointer-events-none block size-full overflow-visible" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
          <line v-for="tick in ticks" :key="tick.y" x1="0" x2="100" :y1="tick.y" :y2="tick.y" class="stroke-line" stroke-width="1" vector-effect="non-scaling-stroke" />
          <polygon :points="area" class="fill-primary-soft" />
          <polyline :points="path" fill="none" class="stroke-primary" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke" />
          <line v-if="shown" :x1="shown.x" :x2="shown.x" y1="0" y2="100" class="stroke-muted" stroke-width="1" vector-effect="non-scaling-stroke" />
        </svg>
        <span
          class="pointer-events-none absolute size-3 -translate-1/2 rounded-full border-[2.5px] border-primary bg-ground"
          aria-hidden="true"
          :style="{ left: `${(shown ?? shape.places[last]!).x}%`, top: `${(shown ?? shape.places[last]!).y}%` }"
        />
        <span v-if="!shown" class="pointer-events-none absolute end-0 text-caption font-bold whitespace-nowrap tabular-nums text-ink" aria-hidden="true" :style="lastPlace" data-testid="worth-chart-last">{{ numberOf(last) }}</span>
        <div
          v-else
          :dir="locale.startsWith('ar') ? 'rtl' : 'ltr'"
          class="pointer-events-none absolute top-0 z-10 rounded-nav border border-line bg-ground px-3 py-2 text-caption whitespace-nowrap text-muted"
          aria-hidden="true"
          :style="{ left: `${shown.x}%`, transform: `translateX(-${shown.x}%)` }"
          data-testid="worth-chart-shown"
        >
          <p class="text-body font-bold text-ink">{{ shown.amount }}</p>
          <p>{{ shown.day }}</p>
          <p v-for="line in shown.lines" :key="line.text" class="flex justify-between gap-4"><span>{{ line.text }}</span> <UiMoney v-bind="line.amount" class="text-ink" /></p>
        </div>
      </div>
    </div>
    <div dir="ltr" class="relative ms-[52px] mt-2 h-5" aria-hidden="true">
      <span v-for="tick in days" :key="tick.key" class="absolute top-0 text-nav font-normal whitespace-nowrap text-muted" :style="{ left: `${tick.at}%`, transform: `translateX(-${tick.key === 'middle' ? 50 : tick.at}%)` }"><bdi>{{ tick.text }}</bdi></span>
    </div>
  </figure>
</template>
