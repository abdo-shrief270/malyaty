<script setup lang="ts">
// A balance day by day, from left to right in both languages. It stays as it is until the day something moves. A second,
// dashed line shows the same with a change. Pointer and arrow keys go through the days and say them.
//
//   points   the balance at the end of each day, in minor units; the first day is today
//   second   the other line, one amount for each of the days
//   marks    days with a dot and words: the lowest ones
//   #head    above it, with the words for what its numbers count in
const props = withDefaults(
  defineProps<{
    points: { on: string; balance: number }[]
    currency: string
    label: string
    second?: number[] | null
    names?: [string, string]
    marks?: { index: number; of: 'first' | 'second'; text: string }[]
    lastLabel?: string
  }>(),
  { second: null, names: undefined, marks: () => [], lastLabel: undefined },
)

const { t, locale } = useI18n()
const { day } = useForecastText()

const unit = computed(() => 10 ** currencyExponent(props.currency))
const first = computed(() => props.points.map((point) => point.balance))
const grid = computed(() => forecastTicks([...first.value, ...(props.second ?? [])], unit.value))
const counts = computed(() => forecastUnit(grid.value.ticks, unit.value))
const line = (values: number[]): string => forecastLine(values, grid.value.low, grid.value.high)
const zero = computed(() => forecastY(0, grid.value.low, grid.value.high))
const area = computed(() => `${line(first.value)}V${zero.value}H0Z`)

const count = computed(() => props.points.length)
const dayNames = computed(() => {
  const inner = forecastMonthDays(props.points.map((point) => point.on)).map((index) => ({ index, x: forecastX(index, count.value), text: day(props.points[index]!.on), anchor: 'middle' }))
  const last = props.points.at(-1)
  return [
    { index: 0, x: 0, text: t('forecast.when.today'), anchor: 'start' },
    ...(props.lastLabel ? [] : inner),
    ...(last && count.value > 1 ? [{ index: count.value - 1, x: 100, text: props.lastLabel ?? day(last.on), anchor: 'end' }] : []),
  ]
})
/** Arabic words among the numbers of a drawing that runs from left to right. */
const run = (text: string): string => (locale.value.startsWith('ar') ? `\u2067${text}\u2069` : text)

const dots = computed(() => {
  const placed = props.marks.map((mark) => {
    const [x, y] = [forecastX(mark.index, count.value), forecastY(mark.of === 'first' ? first.value[mark.index]! : props.second![mark.index]!, grid.value.low, grid.value.high)]
    return { ...mark, x, y, isEnd: x > 50, isBelow: false }
  })
  // Under the lowest day there is nothing of its own line.
  if (placed.length === 1 && placed[0]!.y < 88) placed[0]!.isBelow = true
  // Two that are close together have their words on both sides.
  const [one, other] = placed
  if (one && other && Math.abs(one.x - other.x) < 35 && Math.abs(one.y - other.y) < 14) (one.y > other.y ? one : other).isBelow = true
  return placed
})

// --- one day at a time ---------------------------------------------------------------------------------------------------
const at = ref<number | null>(null)
const plot = useTemplateRef<HTMLElement>('plot')
watch(() => props.points, () => (at.value = null))
const money = (amount: number): string => formatMoney(amount, props.currency, locale.value)
const shown = computed(() => {
  if (at.value === null || !props.points[at.value]) return null
  const index = at.value
  const rows = [{ key: 'first', name: props.names?.[0], amount: first.value[index]! }, ...(props.second ? [{ key: 'second', name: props.names?.[1], amount: props.second[index]! }] : [])]
  return { index, x: forecastX(index, count.value), day: index ? day(props.points[index]!.on, 'long') : t('forecast.when.today'), rows: rows.map((row) => ({ ...row, y: forecastY(row.amount, grid.value.low, grid.value.high) })) }
})
const spoken = computed(() => {
  const now = shown.value
  return now ? `${now.day}: ${now.rows.map((row) => (row.name ? `${row.name}, ${money(row.amount)}` : money(row.amount))).join('; ')}` : t('forecast.chart.none')
})

function follow(event: PointerEvent): void {
  const box = plot.value?.getBoundingClientRect()
  if (!box?.width) return
  at.value = Math.round(Math.min(1, Math.max(0, (event.clientX - box.left) / box.width)) * (count.value - 1))
}
function go(event: KeyboardEvent): void {
  const now = at.value ?? 0
  const to = { ArrowRight: now + 1, ArrowUp: now + 1, ArrowLeft: now - 1, ArrowDown: now - 1, PageUp: now + 7, PageDown: now - 7, Home: 0, End: count.value - 1 }[event.key]
  if (event.key === 'Escape') at.value = null
  if (to === undefined) return
  event.preventDefault()
  at.value = Math.min(count.value - 1, Math.max(0, to))
}
</script>

<template>
  <figure class="flex flex-col gap-3" data-testid="forecast-chart">
    <slot name="head" :unit="t(`forecast.chart.unit.${counts}`, { currency: currencyInText(currency, locale) })" />
    <div dir="ltr" class="ps-11 pt-2">
      <div
        ref="plot"
        class="relative h-[220px] touch-pan-y lg:h-[250px]"
        tabindex="0"
        role="slider"
        aria-orientation="horizontal"
        :aria-label="label"
        aria-valuemin="0"
        :aria-valuemax="count - 1"
        :aria-valuenow="at ?? 0"
        :aria-valuetext="spoken"
        data-testid="chart-days"
        @pointermove="follow"
        @pointerdown="follow"
        @pointerleave="at = null"
        @focus="at ??= 0"
        @blur="at = null"
        @keydown="go"
      >
        <svg class="block size-full overflow-visible" aria-hidden="true">
          <g v-for="tick in grid.ticks" :key="tick.value">
            <line x1="0" x2="100%" :y1="`${tick.y}%`" :y2="`${tick.y}%`" :class="tick.value === 0 ? 'stroke-muted/60' : 'stroke-line'" stroke-width="1" />
            <text x="0" dx="-10" :y="`${tick.y}%`" dy="0.35em" text-anchor="end" class="fill-muted text-nav tabular-nums">{{ forecastTickText(tick.value, unit, counts) }}</text>
          </g>
          <svg viewBox="0 0 100 100" preserveAspectRatio="none" width="100%" height="100%" class="overflow-visible">
            <path :d="area" class="fill-primary-soft" data-testid="line-area" />
            <path v-if="second" :d="line(second)" fill="none" class="stroke-attention" stroke-width="2" stroke-dasharray="6 5" stroke-linejoin="round" vector-effect="non-scaling-stroke" data-testid="line-second" />
            <path :d="line(first)" fill="none" class="stroke-primary" stroke-width="2.5" stroke-linejoin="round" vector-effect="non-scaling-stroke" data-testid="line-first" />
          </svg>
          <!-- Today. -->
          <line x1="0" x2="0" y1="0" y2="100%" class="stroke-muted/60" stroke-width="1" />
          <template v-for="dot in dots" :key="dot.of">
            <circle :cx="`${dot.x}%`" :cy="`${dot.y}%`" r="5" class="fill-ground" :class="dot.of === 'first' ? 'stroke-primary' : 'stroke-attention'" stroke-width="2.5" />
            <text :x="`${dot.x}%`" :y="`${dot.y}%`" :dx="dot.isEnd ? -9 : 9" :dy="dot.isBelow ? 20 : -11" :text-anchor="dot.isEnd ? 'end' : 'start'" class="fill-ink stroke-primary-soft text-caption font-bold tabular-nums" stroke-width="5" stroke-linejoin="round" paint-order="stroke" data-testid="chart-mark">{{ run(dot.text) }}</text>
          </template>
          <template v-if="shown">
            <line :x1="`${shown.x}%`" :x2="`${shown.x}%`" y1="0" y2="100%" class="stroke-muted" stroke-width="1" />
            <circle v-for="row in shown.rows" :key="row.key" :cx="`${shown.x}%`" :cy="`${row.y}%`" r="5" class="stroke-ground" :class="row.key === 'first' ? 'fill-primary' : 'fill-attention'" stroke-width="2" />
          </template>
        </svg>
        <div
          v-if="shown"
          class="pointer-events-none absolute top-0 z-10 max-w-[min(260px,70%)] rounded-nav bg-ink px-3 py-2 text-caption text-white"
          :style="shown.x > 50 ? { right: `calc(${100 - shown.x}% + 12px)` } : { left: `calc(${shown.x}% + 12px)` }"
          :dir="locale.startsWith('ar') ? 'rtl' : 'ltr'"
          aria-hidden="true"
          data-testid="chart-tip"
        >
          <p>{{ shown.day }}</p>
          <p v-for="row in shown.rows" :key="row.key" class="flex items-center gap-2">
            <svg v-if="row.name" width="14" height="4" class="shrink-0"><line x1="0" x2="14" y1="2" y2="2" class="stroke-white" stroke-width="3" :stroke-dasharray="row.key === 'second' ? '4 3' : undefined" /></svg>
            <span><b>{{ money(row.amount) }}</b><span v-if="row.name" class="ms-1.5 wrap-anywhere">{{ row.name }}</span></span>
          </p>
        </div>
      </div>
      <div class="relative mt-2 h-5" aria-hidden="true">
        <span v-for="name in dayNames" :key="name.index" class="absolute top-0 text-nav font-normal! whitespace-nowrap text-muted" :class="{ 'max-sm:hidden': name.anchor === 'middle' && name.x > 66 }" :style="name.anchor === 'end' ? { right: '0' } : { left: `${name.x}%`, transform: name.anchor === 'middle' ? 'translateX(-50%)' : undefined }"><bdi>{{ name.text }}</bdi></span>
      </div>
    </div>
    <figcaption v-if="second && names" class="flex flex-wrap gap-x-5 gap-y-1.5 text-caption text-ink" data-testid="chart-legend">
      <span v-for="(name, index) in names" :key="index" class="inline-flex min-w-0 items-center gap-2">
        <svg width="22" height="4" class="shrink-0" aria-hidden="true"><line x1="0" x2="22" y1="2" y2="2" :class="index ? 'stroke-attention' : 'stroke-primary'" stroke-width="3" :stroke-dasharray="index ? '6 3' : undefined" /></svg>
        <span class="wrap-anywhere">{{ name }}</span>
      </span>
    </figcaption>
  </figure>
</template>
