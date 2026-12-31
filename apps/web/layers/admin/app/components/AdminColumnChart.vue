<script setup lang="ts">
export interface AdminChartColumn {
  key: string
  /** The day, under the chart and in the table. */
  name: string
  value: number
}

// One value for each day, as columns. Time runs left to right in both languages (docs/06 section 5). The highest one has its
// number on it, the pointer gets the others, and a screen reader gets all of them as a table.
const props = withDefaults(
  defineProps<{
    columns: AdminChartColumn[]
    /** What the numbers are, for the table. */
    label: string
    nameLabel: string
    valueLabel: string
    format?: (value: number) => string
    /** Only whole numbers beside the lines: for things that are counted. */
    whole?: boolean
  }>(),
  { format: String, whole: true },
)

const HEIGHT = 190
const values = computed(() => props.columns.map((column) => column.value))
const ticks = computed(() => valueTicks(Math.max(0, ...values.value), { whole: props.whole }))
const top = computed(() => ticks.value.at(-1)!)
const percent = (value: number): number => (value / top.value) * 100

const pointed = ref<number | null>(null)
watch(() => props.columns, () => (pointed.value = null))
const highest = computed(() => (Math.max(0, ...values.value) > 0 ? values.value.lastIndexOf(Math.max(...values.value)) : null))
const marked = computed(() => pointed.value ?? highest.value)
/** Along the chart in percent. The words over an outer column are moved back by as much, so they stay inside. */
const along = computed(() => (marked.value === null ? 0 : ((marked.value + 0.5) / props.columns.length) * 100))

const names = computed(() => {
  const last = props.columns.length - 1
  return [...new Set([0, Math.round(last / 2), last])].flatMap((index) => props.columns[index]?.name ?? [])
})
</script>

<template>
  <figure class="relative" data-testid="column-chart">
    <div dir="ltr" aria-hidden="true" class="mt-7 flex">
      <div class="relative w-10 shrink-0" :style="{ height: `${HEIGHT}px` }">
        <span v-for="tick in ticks" :key="tick" class="absolute end-2 translate-y-1/2 text-nav font-normal tabular-nums text-muted" :style="{ bottom: `${percent(tick)}%` }">{{ format(tick) }}</span>
      </div>
      <div class="min-w-0 flex-1">
        <div class="relative" :style="{ height: `${HEIGHT}px` }" @pointerleave="pointed = null">
          <div v-for="tick in ticks" :key="tick" class="absolute inset-x-0 border-t border-line" :style="{ bottom: `${percent(tick)}%` }" />
          <div class="absolute inset-0 flex" :class="columns.length > 45 ? 'gap-px' : 'gap-0.5'">
            <div v-for="(column, index) in columns" :key="column.key" class="flex h-full min-w-0 flex-1 items-end justify-center" :data-column="column.key" @pointerenter="pointed = index">
              <div class="w-full max-w-[22px] rounded-t-[4px] forced-colors:bg-[CanvasText]" :class="pointed === index ? 'bg-primary-strong' : 'bg-primary'" :style="{ height: `${percent(column.value)}%` }" />
            </div>
          </div>
          <p
            v-if="marked !== null"
            class="pointer-events-none absolute pb-1 text-nav font-bold whitespace-nowrap tabular-nums"
            :style="{ bottom: `${percent(columns[marked]!.value)}%`, left: `${along}%`, transform: `translateX(-${pointed === null ? 50 : along}%)` }"
            data-testid="chart-mark"
          >
            <span v-if="pointed === null" class="text-ink">{{ format(columns[marked]!.value) }}</span>
            <bdi v-else class="block rounded-nav bg-ink px-2.5 py-1 text-white">{{ columns[marked]!.name }}: {{ format(columns[marked]!.value) }}</bdi>
          </p>
        </div>
        <div class="mt-2 flex justify-between gap-2 text-nav font-normal text-muted">
          <bdi v-for="name in names" :key="name">{{ name }}</bdi>
        </div>
      </div>
    </div>
    <!-- A table alone does not shrink to nothing: it would make the page longer. -->
    <div class="sr-only">
      <table>
        <caption>{{ label }}</caption>
        <thead><tr><th scope="col">{{ nameLabel }}</th><th scope="col">{{ valueLabel }}</th></tr></thead>
        <tbody>
          <tr v-for="column in columns" :key="column.key"><th scope="row">{{ column.name }}</th><td>{{ format(column.value) }}</td></tr>
        </tbody>
      </table>
    </div>
  </figure>
</template>
