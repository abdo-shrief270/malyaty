<script setup lang="ts">
import type { ChartColumn, ChartTone } from '../utils/columns'

// Columns over time, from left to right in both languages (docs/06 section 5). What is above zero stands on the line and
// what is below hangs from it, so nothing depends on the colour. Every number is also in the list that comes with it;
// `label` says to a screen reader what this shows.
const props = defineProps<{ columns: ChartColumn[]; label: string; legend: { tone: ChartTone; text: string }[]; note?: string }>()

const shape = computed(() => chartShape(props.columns))
const ticks = computed(() =>
  chartTicks(props.columns.length).map((index) => {
    const isWide = props.columns.length > 4
    const [first, last] = [isWide && index === 0, isWide && index === props.columns.length - 1]
    return {
      key: props.columns[index]!.key,
      text: props.columns[index]!.tick,
      // The outer names of many columns stay inside the chart.
      at: first ? 0 : last ? 100 : ((index + 0.5) / props.columns.length) * 100,
      shift: first ? 0 : last ? -100 : -50,
    }
  }),
)

// Incoming and outgoing as in the amounts: `positive`, and `ink`.
const fills: Record<ChartTone, string> = { in: 'fill-positive', out: 'fill-ink', balance: 'fill-primary' }
</script>

<template>
  <figure class="flex flex-col gap-3" data-testid="chart">
    <figcaption class="flex flex-wrap items-center gap-x-5 gap-y-1 text-caption text-muted">
      <span v-for="item in legend" :key="item.tone" class="inline-flex items-center gap-2">
        <svg width="12" height="12" aria-hidden="true"><rect width="12" height="12" rx="3" :class="fills[item.tone]" /></svg>
        {{ item.text }}
      </span>
      <span v-if="note" class="wrap-anywhere">{{ note }}</span>
    </figcaption>
    <div dir="ltr">
      <svg class="block h-48 w-full overflow-visible lg:h-56" role="img" :aria-label="label">
        <g v-for="column in columns.length" :key="column">
          <title>{{ columns[column - 1]!.title }}</title>
          <!-- What the pointer finds: the whole height of the column. -->
          <rect :x="`${((column - 1) / columns.length) * 100}%`" y="0" :width="`${100 / columns.length}%`" height="100%" fill="transparent" />
        </g>
        <rect v-for="bar in shape.bars" :key="bar.key" :x="`${bar.x}%`" :y="`${bar.y}%`" :width="`${bar.width}%`" :height="`${bar.height}%`" :rx="columns.length > 24 ? 0 : 3" class="pointer-events-none" :class="fills[bar.tone]" :data-tone="bar.tone" />
        <line x1="0" x2="100%" :y1="`${shape.line}%`" :y2="`${shape.line}%`" class="stroke-muted" stroke-width="1" />
      </svg>
      <div class="relative mt-2 h-5" aria-hidden="true">
        <span v-for="tick in ticks" :key="tick.key" class="absolute top-0 text-nav whitespace-nowrap text-muted" :style="{ insetInlineStart: `${tick.at}%`, transform: `translateX(${tick.shift}%)` }"><bdi>{{ tick.text }}</bdi></span>
      </div>
    </div>
  </figure>
</template>
