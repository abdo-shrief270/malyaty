<script setup lang="ts">
import type { ApiPage } from '~/types/api'
import type { Goal, GoalsWidgetData } from '../types/goals'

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
  // It holds the goals that still need money. Whether some are reached is asked only when there are none of those.
  const isReached = data.goals.length ? false : await api.get<ApiPage<Goal>>('/goals', { query: { limit: 1, filter: { status: 'reached' } } }).then((page) => page.data.length > 0, () => false)
  return { goals: data.goals, isReached }
})
const shown = computed(() => widget.data.value?.goals ?? [])
/** All there are. */
const isReached = computed(() => widget.data.value?.isReached ?? false)
const canAdd = computed(() => can('goals.create'))
</script>

<template>
  <UiCard :title="t('goals.widget.title')" data-testid="goals-widget">
    <template v-if="shown.length || isReached" #action>
      <NuxtLink :to="localePath('/app/goals')" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-goals">{{ t('work.see_all') }}</NuxtLink>
    </template>
    <UiAsync :pending="widget.pending.value" :error="widget.error.value" :empty="!shown.length" @retry="widget.load()">
      <template #empty>
        <UiEmptyState :message="t(!isReached ? 'goals.widget.empty' : canAdd ? 'goals.widget.reached' : 'goals.widget.reached_viewer')" :action-label="canAdd ? t('goals.add') : undefined" :action-to="canAdd ? localePath('/app/goals/new') : undefined" />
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
