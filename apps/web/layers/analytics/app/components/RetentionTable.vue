<script setup lang="ts">
import type { Growth } from '../types/analytics'

// Of the people who joined in a week, how many were here again in each of the four weeks after it. The stronger the ground,
// the more came back; the number says it.
defineProps<{ weeks: Growth['retention'] }>()

const { t } = useI18n()
const labels = useAdminLabels()

const columns = computed(() => [
  { key: 'week', label: t('analytics.growth.joined_week') },
  { key: 'people', label: t('analytics.growth.people') },
  ...[1, 2, 3, 4].map((week) => ({ key: `after-${week}`, label: t(`analytics.growth.after_${week}`) })),
])
const share = (count: number, people: number): number => Math.round((count / people) * 100)
const shade = (percent: number): string => (percent < 50 ? 'bg-primary-soft' : percent < 60 ? 'bg-primary/22' : 'bg-primary/38')
</script>

<template>
  <UiTable :columns="columns" :rows="weeks" :row-key="(week) => week.week_start" :caption="t('analytics.growth.retention')" data-testid="retention">
    <template #cell-week="{ row }"><span class="font-semibold">{{ labels.dayMonth(row.week_start) }}</span></template>
    <template #cell-people="{ row }"><span class="tabular-nums">{{ labels.count(row.people) }}</span></template>
    <template v-for="week in 4" :key="week" #[`cell-after-${week}`]="{ row }">
      <span v-if="row.after[week - 1] === null" class="text-muted">{{ t('analytics.growth.not_yet') }}</span>
      <span v-else-if="!row.people" class="text-muted">–</span>
      <span v-else class="inline-block min-w-[74px] rounded-lg px-2.5 py-1.5 text-center font-semibold tabular-nums" :class="shade(share(row.after[week - 1]!, row.people))" :title="t('analytics.growth.of_people', { count: labels.count(row.after[week - 1]!), people: labels.count(row.people) })">{{ labels.percent(share(row.after[week - 1]!, row.people)) }}</span>
    </template>
  </UiTable>
</template>
