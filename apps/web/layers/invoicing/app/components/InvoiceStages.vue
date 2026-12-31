<script setup lang="ts">
import type { Milestone } from '#layers/projects/app/types/projects'

// Chooses a stage of the project to put on the invoice.
const open = defineModel<boolean>('open', { default: false })
defineProps<{ stages: readonly Milestone[] }>()
const emit = defineEmits<{ choose: [stage: Milestone] }>()

const { t, locale } = useI18n()

function choose(stage: Milestone): void {
  open.value = false
  emit('choose', stage)
}
</script>

<template>
  <UiDialog v-model:open="open" :title="t('invoices.stages.title')" :description="t(stages.length ? 'invoices.stages.text' : 'invoices.stages.none')">
    <UiList v-if="stages.length">
      <li v-for="stage in stages" :key="stage.id">
        <button type="button" class="flex min-h-14 w-full items-center justify-between gap-4 py-2 text-start text-row text-ink hover:text-primary" :data-stage="stage.id" @click="choose(stage)">
          <span class="min-w-0">
            <span class="block break-words"><bdi>{{ stage.title }}</bdi></span>
            <span v-if="stage.due_on" class="block text-caption font-normal text-muted">{{ formatDate(stage.due_on, locale) }}</span>
          </span>
          <UiMoney v-bind="stage.amount" class="text-amount" />
        </button>
      </li>
    </UiList>
    <template #actions><UiButton variant="secondary" size="sm" data-testid="stages-close" @click="open = false">{{ t('common.cancel') }}</UiButton></template>
  </UiDialog>
</template>
