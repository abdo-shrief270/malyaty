<script setup lang="ts">
// The states of a report around its content. A filter the API refuses (what it names was removed, or is of the other type)
// is not to be tried again but to be taken away.
const props = defineProps<{ pending: boolean; error: unknown }>()
const emit = defineEmits<{ retry: []; clear: [] }>()

const { t } = useI18n()
const isFilter = computed(() => isApiError(props.error) && Object.keys(props.error.fields).some((name) => name.startsWith('filter.')))

/** The button goes away with the error. */
async function act(what: 'retry' | 'clear'): Promise<void> {
  if (what === 'retry') emit('retry')
  else emit('clear')
  await keepFocus('#report')
}
</script>

<template>
  <div v-if="!pending && isFilter" role="alert" class="flex flex-col items-start gap-3 py-2" data-testid="filter-gone">
    <p class="text-body text-ink">{{ t('reports.filter.gone') }}</p>
    <UiButton variant="secondary" size="sm" data-testid="filter-gone-clear" @click="act('clear')">{{ t('reports.filter.clear') }}</UiButton>
  </div>
  <UiAsync v-else :pending="pending" :error="error" @retry="act('retry')">
    <template #loading>
      <div class="flex flex-col gap-4"><UiSkeleton shape="text" :count="2" /><UiSkeleton shape="card" /></div>
    </template>
    <slot />
  </UiAsync>
</template>
