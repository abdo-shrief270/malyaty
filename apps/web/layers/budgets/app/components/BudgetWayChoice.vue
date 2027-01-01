<script setup lang="ts">
import type { PlanWay } from '../composables/useBudgetSetup'

// The three ways to plan, as one choice.
const model = defineModel<PlanWay>({ required: true })
defineProps<{ disabled?: boolean }>()

const { t } = useI18n()
const id = useId()
const icons: Record<PlanWay, string> = { category_limit: 'gauge', envelope: 'mail-open', percentage: 'chart-pie' }
</script>

<template>
  <fieldset class="min-w-0" :disabled="disabled">
    <legend class="sr-only">{{ t('budgets.setup.title') }}</legend>
    <div class="grid gap-[14px] md:grid-cols-3">
      <label
        v-for="way in PLAN_WAYS"
        :key="way"
        class="relative flex cursor-pointer gap-3.5 rounded-card border-2 p-[18px] has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-primary md:flex-col md:gap-3"
        :class="model === way ? 'border-primary bg-primary-soft' : 'border-transparent bg-surface hover:bg-line'"
      >
        <input v-model="model" type="radio" class="absolute inset-0 size-full cursor-pointer opacity-0" :name="id" :value="way" :data-testid="`way-${way}`">
        <span class="inline-flex size-10 shrink-0 items-center justify-center rounded-full bg-ground text-primary-strong" aria-hidden="true"><UiIcon :name="icons[way]" :size="20" /></span>
        <span class="flex min-w-0 flex-col gap-1.5">
          <span class="text-row text-ink">{{ t(`budgets.ways.${way}.title`) }}</span>
          <span class="text-caption" :class="model === way ? 'text-ink' : 'text-muted'">{{ t(`budgets.ways.${way}.text`) }}</span>
        </span>
      </label>
    </div>
  </fieldset>
</template>
