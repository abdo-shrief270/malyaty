<script setup lang="ts">
import { CircleAlert, CircleCheck, CirclePause, CircleX } from '@lucide/vue'
import type { ServiceState, SystemReport, SystemService } from '../types/operations'

// Each service with its state: an icon and a word, and what is wrong when something is.
const props = defineProps<{ report: SystemReport }>()

const { t, te } = useI18n()
const labels = useAdminLabels()

const looks = {
  working: { icon: CircleCheck, kind: 'positive' },
  warning: { icon: CircleAlert, kind: 'attention' },
  down: { icon: CircleX, kind: 'danger' },
  off: { icon: CirclePause, kind: 'neutral' },
} as const satisfies Record<ServiceState, unknown>

function captions({ key, state, last_at: last }: SystemService): string[] {
  // Rates that never came are not old ones. When they could not be asked for, nobody knows.
  if (key === 'exchange_rates' && !last && state === 'warning') return [t('operations.services.never')]
  const why = `operations.services.why.${key}_${state}`
  return [
    ...(te(why) ? [t(why)] : []),
    ...(key === 'queue' && props.report.queue.workers ? [labels.plural('operations.services.workers', props.report.queue.workers)] : []),
    ...(last && te(`operations.services.last.${key}`) ? [t(`operations.services.last.${key}`, { when: labels.recent(last) })] : []),
  ]
}
</script>

<template>
  <UiCard :title="t('operations.services.title')">
    <UiList data-testid="services">
      <UiListRow v-for="service in report.services" :key="service.key" :title="t(`operations.services.names.${service.key}`)" :data-service="service.key" :data-state="service.state">
        <template v-if="captions(service).length" #caption>{{ captions(service).join(' · ') }}</template>
        <template #end>
          <UiStatus :kind="looks[service.state].kind"><span class="inline-flex items-center gap-1.5"><UiIcon :icon="looks[service.state].icon" :size="17" />{{ t(`operations.services.states.${service.state}`) }}</span></UiStatus>
        </template>
      </UiListRow>
    </UiList>
  </UiCard>
</template>
