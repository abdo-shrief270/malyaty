<script setup lang="ts">
import type { TimedTask } from '../types/operations'

// What the product does by the clock, and when each last ran.
defineProps<{ tasks: TimedTask[] }>()

const { t, locale } = useI18n()
const labels = useAdminLabels()
const { timedTask } = useTaskNames()

/** `every day at 06:00`: the time of the day is that of the next run, in the viewer's zone. */
function rhythm(task: TimedTask): string {
  const time = new Intl.DateTimeFormat(intlLocale(locale.value), { timeStyle: 'short', numberingSystem: 'latn' }).format(new Date(task.next_run_at))
  return ['five_minutes', 'hour', 'day'].includes(task.every) ? t(`operations.every.${task.every}`, { time }) : t('operations.every.other', { next: labels.when(task.next_run_at) })
}
</script>

<template>
  <UiCard :title="t('operations.timed_title')" :description="t('operations.timed_text')">
    <p v-if="!tasks.length" class="text-body text-muted" data-testid="timed-empty">{{ t('operations.timed_empty') }}</p>
    <UiList v-else data-testid="timed">
      <UiListRow v-for="task in tasks" :key="task.key" :title="timedTask(task.key)" :caption="rhythm(task)" :data-timed="task.key">
        <template #end>
          <span class="flex flex-col items-end text-caption text-muted">
            <span>{{ task.last_run_at ? labels.recent(task.last_run_at) : t('admin.not_yet') }}</span>
            <UiStatus v-if="task.last_result === 'failed'" kind="danger">{{ t('operations.timed_failed') }}</UiStatus>
          </span>
        </template>
      </UiListRow>
    </UiList>
  </UiCard>
</template>
