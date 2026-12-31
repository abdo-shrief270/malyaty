<script setup lang="ts">
import type { UserActivity } from '../types/analytics'

// On which of the last days somebody used the app. The strip is for the eye; the days are named for a screen reader.
const props = defineProps<{ days: UserActivity['days'] }>()

const { t } = useI18n()
const labels = useAdminLabels()

const used = computed(() => props.days.filter((day) => day.used))
const title = computed(() => labels.plural('analytics.user.days', used.value.length, { days: labels.count(props.days.length) }))
</script>

<template>
  <UiCard :title="title" data-testid="days-used">
    <div role="img" :aria-label="used.length ? t('analytics.user.days_list', { days: labels.list(used.map((day) => labels.dayMonth(day.date))) }) : t('analytics.user.days_none')">
      <div dir="ltr" class="flex gap-[3px]">
        <span v-for="day in days" :key="day.date" :title="labels.dayMonth(day.date)" class="h-[26px] max-w-[22px] flex-1 rounded-[4px]" :class="day.used ? 'bg-primary forced-colors:bg-[CanvasText]' : 'bg-line'" :data-used="day.used" />
      </div>
      <div v-if="days.length" dir="ltr" class="mt-1.5 flex justify-between text-nav font-normal text-muted" :style="{ maxWidth: `${days.length * 25}px` }">
        <bdi>{{ labels.dayMonth(days[0]!.date) }}</bdi><bdi>{{ labels.dayMonth(days.at(-1)!.date) }}</bdi>
      </div>
    </div>
  </UiCard>
</template>
