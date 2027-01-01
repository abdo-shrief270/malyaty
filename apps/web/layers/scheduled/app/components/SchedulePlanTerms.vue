<script setup lang="ts">
import type { ScheduledItem } from '../types/scheduled'

// The terms of something paid in parts: each payment, how many, the whole, and what else belongs to its kind.
const props = defineProps<{ item: ScheduledItem }>()
const { t } = useI18n()
const { terms } = usePlanText()
const facts = computed(() => terms(props.item))
</script>

<template>
  <dl class="flex flex-col divide-y divide-line" data-testid="plan-terms">
    <div v-for="fact in facts" :key="fact.key" class="flex flex-wrap items-baseline justify-between gap-x-4 py-3">
      <dt class="text-body text-muted">{{ t(`scheduled.plan.facts.${fact.key}`) }}</dt>
      <dd class="text-body text-ink" :data-fact="fact.key">{{ fact.text }}</dd>
    </div>
  </dl>
</template>
