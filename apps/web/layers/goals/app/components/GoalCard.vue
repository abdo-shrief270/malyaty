<script setup lang="ts">
import type { Goal } from '../types/goals'

// One goal in the list: how far it is, and what gets there. `can.contribute` says who may put money aside.
defineProps<{ goal: Goal }>()
defineEmits<{ put: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const { money, isReached, byDay, hint } = useGoalText()
</script>

<template>
  <section class="flex flex-col gap-3 rounded-card bg-surface p-[22px]" :data-goal-id="goal.id">
    <div class="flex items-center gap-3">
      <span class="inline-flex size-10 shrink-0 items-center justify-center rounded-full bg-ground text-primary-strong" aria-hidden="true"><UiIcon name="target" :size="20" /></span>
      <div class="min-w-0">
        <h2 class="text-section break-words text-ink">
          <NuxtLink :to="localePath(`/app/goals/${goal.id}`)" class="touch-area hover:text-primary" data-testid="goal-link"><bdi>{{ goal.name }}</bdi></NuxtLink>
        </h2>
        <p class="text-caption text-muted">{{ byDay(goal) }}</p>
      </div>
    </div>
    <div>
      <p class="text-stat-lg text-ink"><UiMoney v-bind="goal.saved" class="max-w-full flex-wrap" /></p>
      <p class="text-caption text-muted">{{ t('goals.of', { amount: money(goal.target) }) }}</p>
    </div>
    <WorkProgress :percent="Math.min(100, goal.percent)" :plain="!isReached(goal)" />
    <UiStatus v-if="isReached(goal)" kind="positive" data-testid="goal-hint">{{ hint(goal) }}</UiStatus>
    <p v-else class="text-body font-semibold text-ink" data-testid="goal-hint">{{ hint(goal) }}</p>
    <div v-if="goal.can.contribute && !isReached(goal)"><UiButton variant="secondary" size="sm" icon="plus" class="bg-ground!" :aria-label="t('work.action_of', { action: t('goals.put_aside'), name: isolate(goal.name) })" data-testid="put-aside" @click="$emit('put')">{{ t('goals.put_aside') }}</UiButton></div>
  </section>
</template>
