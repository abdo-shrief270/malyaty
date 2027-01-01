<script setup lang="ts">
import type { PlanSwitch } from '../utils/budget-plan'

// The switches of a limit. One that is null is not the same for every limit: it stays as it is until somebody touches it.
const near = defineModel<PlanSwitch>('near', { required: true })
const used = defineModel<PlanSwitch>('used', { required: true })
const carry = defineModel<PlanSwitch>('carry', { required: true })
withDefaults(defineProps<{ hasCarry?: boolean }>(), { hasCarry: true })

const { t } = useI18n()
const isMixed = computed(() => [near.value, used.value, carry.value].includes(null))
</script>

<template>
  <div class="flex flex-col items-start gap-1">
    <UiSwitch :model-value="near ?? false" :label="t('budgets.alerts.near')" data-testid="alert-near" @update:model-value="near = $event" />
    <UiSwitch :model-value="used ?? false" :label="t('budgets.alerts.used')" data-testid="alert-used" @update:model-value="used = $event" />
    <UiSwitch v-if="hasCarry" :model-value="carry ?? false" :label="t('budgets.alerts.carry')" data-testid="carry-over" @update:model-value="carry = $event" />
    <p v-if="isMixed" class="text-caption text-muted" data-testid="alerts-mixed">{{ t('budgets.alerts.mixed') }}</p>
  </div>
</template>
