<script setup lang="ts">
// Home: the dashboard. Its content is whatever `GET /me/capabilities` lists (CLAUDE.md rule 6): quick actions as
// action tiles and widgets on a grid, each looked up by key in the registries feature layers add to. A key no
// layer registered is ignored (docs/04, section 6). With no module providing anything yet, the page says so and
// points at the features page. Each member arranges the widgets for themself (<ArrangeHomeDialog>).
const { t } = useI18n()
const localePath = useLocalePath()
const session = useSession()
const { widgets, quickActions, allHidden } = useDashboard()
const arranging = ref(false)

useHead({ title: () => t('dashboard.title') })

// Widget sizes on a 12-column grid: four `sm` tiles or two `lg` cards per row on wide screens; on a phone `sm`
// tiles sit two per row and everything else takes the full width. An unknown size is laid out like `md`.
const spans: Record<string, string> = {
  sm: 'col-span-6 lg:col-span-3',
  md: 'col-span-12 md:col-span-6 lg:col-span-4',
  lg: 'col-span-12 lg:col-span-6',
  full: 'col-span-12',
}
const span = (size: string): string => spans[size] ?? 'col-span-12 md:col-span-6 lg:col-span-4'

const firstName = computed(() => session.user.value?.name.trim().split(/\s+/)[0] ?? '')
</script>

<template>
  <div>
    <UiPageHeader :title="t('dashboard.title')" :caption="firstName ? t('dashboard.greeting', { name: firstName }) : undefined">
      <template #actions>
        <UiButton variant="secondary" icon="sliders" data-testid="arrange-home" @click="arranging = true">{{ t('dashboard.arrange.action') }}</UiButton>
      </template>
    </UiPageHeader>

    <section v-if="quickActions.length" class="mb-[22px] grid grid-cols-3 gap-3 sm:flex sm:flex-wrap" :aria-label="t('dashboard.quick_actions')" data-testid="quick-actions">
      <UiActionTile
        v-for="(action, index) in quickActions"
        :key="action.key"
        :label="action.label"
        :icon-component="action.icon"
        :to="action.to"
        :primary="index === 0"
        :data-quick-action="action.key"
        @click="action.run?.()"
      />
    </section>

    <div v-if="widgets.length" class="grid grid-cols-12 gap-[18px] lg:gap-[22px]" data-testid="widgets">
      <div v-for="widget in widgets" :key="widget.key" :class="span(widget.size)" :data-widget="widget.key">
        <!-- One widget failing must not take the dashboard down with it. -->
        <NuxtErrorBoundary>
          <component :is="widget.component" :widget-key="widget.key" :size="widget.size" />
          <template #error="{ clearError }">
            <UiCard>
              <UiErrorState :message="t('dashboard.widget_failed')" @retry="clearError()" />
            </UiCard>
          </template>
        </NuxtErrorBoundary>
      </div>
    </div>

    <UiEmptyState v-else-if="allHidden" :message="t('dashboard.all_hidden')" :action-label="t('dashboard.arrange.action')" action-icon="sliders" data-testid="all-hidden" @action="arranging = true" />
    <UiEmptyState
      v-else-if="!quickActions.length"
      :message="t('dashboard.empty')"
      :action-label="t('dashboard.empty_action')"
      action-icon="toggle"
      :action-to="localePath('/app/settings/features')"
    />
    <ArrangeHomeDialog v-model:open="arranging" />
  </div>
</template>
