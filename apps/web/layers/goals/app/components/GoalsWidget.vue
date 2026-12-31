<script setup lang="ts">
import type { GoalsWidgetData } from '../types/goals'

// The dashboard widget `goals`: the ones whose day comes first, and what each month takes.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { money, hint } = useGoalText()

const widget = useRecord(async () => {
  const { widgets } = await api.get<{ widgets: { key: string; data: GoalsWidgetData | null }[] }>('/dashboard', { query: { keys: 'goals' } })
  const data = widgets[0]?.data
  if (!data) throw new Error('The dashboard has no data for this widget.')
  return data
})
const shown = computed(() => widget.data.value?.goals ?? [])
</script>

<template>
  <UiCard :title="t('goals.widget.title')" data-testid="goals-widget">
    <template v-if="shown.length" #action>
      <NuxtLink :to="localePath('/app/goals')" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-goals">{{ t('work.see_all') }}</NuxtLink>
    </template>
    <UiAsync :pending="widget.pending.value" :error="widget.error.value" :empty="!shown.length" @retry="widget.load()">
      <template #empty>
        <UiEmptyState :message="t('goals.widget.empty')" :action-label="can('goals.create') ? t('goals.add') : undefined" :action-to="can('goals.create') ? localePath('/app/goals/new') : undefined" />
      </template>
      <ul class="flex flex-col gap-4">
        <li v-for="goal in shown" :key="goal.id" class="flex flex-col gap-1.5" :data-goal-id="goal.id">
          <p class="flex flex-wrap items-baseline justify-between gap-x-2.5">
            <NuxtLink :to="localePath(`/app/goals/${goal.id}`)" class="touch-area min-w-0 text-body font-semibold break-words text-ink hover:text-primary"><bdi>{{ goal.name }}</bdi></NuxtLink>
            <span class="text-caption text-muted">{{ t('goals.saved_of', { saved: money(goal.saved), amount: money(goal.target) }) }}</span>
          </p>
          <WorkProgress :percent="Math.min(100, goal.percent)" plain />
          <p class="text-caption text-muted">{{ hint(goal) }}</p>
        </li>
      </ul>
    </UiAsync>
  </UiCard>
</template>
