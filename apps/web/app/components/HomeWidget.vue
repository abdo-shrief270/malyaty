<script setup lang="ts">
import type { DashboardWidget } from '../composables/useDashboard'

// One widget of the home page. One that fails must not take the page down with it.
//
//   calm    the page has a hero: what is empty in it is not loud about it
//   @says   once for each visit: whether it has something to say (<UiAsync> in it knows)
const props = withDefaults(defineProps<{ widget: Pick<DashboardWidget, 'key' | 'size' | 'component'>; calm?: boolean }>(), { calm: false })
const emit = defineEmits<{ says: [something: boolean] }>()

const { t } = useI18n()
let hasSaid = false
provideWidgetPlace({
  isCalm: toRef(props, 'calm'),
  says: (something) => {
    // Later changes leave it where it is: somebody is using it.
    if (!hasSaid) emit('says', something)
    hasSaid = true
  },
})
</script>

<template>
  <div :data-widget="widget.key">
    <NuxtErrorBoundary>
      <component :is="widget.component" :widget-key="widget.key" :size="widget.size" :class="{ 'h-full': calm }" />
      <template #error="{ clearError }">
        <UiCard>
          <UiErrorState :message="t('dashboard.widget_failed')" @retry="clearError()" />
        </UiCard>
      </template>
    </NuxtErrorBoundary>
  </div>
</template>
