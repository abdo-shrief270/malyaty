<script setup lang="ts">
import { Circle } from '@lucide/vue'
import type { UserActivity } from '../types/analytics'

// How far somebody got, step by step, and when.
defineProps<{ steps: UserActivity['steps'] }>()

const { t } = useI18n()
const labels = useAdminLabels()
</script>

<template>
  <UiCard :title="t('analytics.user.steps')">
    <UiList data-testid="first-steps">
      <UiListRow v-for="step in steps" :key="step.key" :title="t(`analytics.user.step.${step.key}`)" :data-step="step.key">
        <template #start>
          <span class="inline-flex size-[34px] items-center justify-center rounded-full bg-ground" :class="step.at ? 'text-positive' : 'text-muted'">
            <UiIcon v-if="step.at" name="check" :size="18" />
            <UiIcon v-else :icon="Circle" :size="10" />
          </span>
        </template>
        <template #end><span class="text-caption text-muted">{{ step.at ? labels.recent(step.at) : t('admin.not_yet') }}</span></template>
      </UiListRow>
    </UiList>
  </UiCard>
</template>
