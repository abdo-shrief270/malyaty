<script setup lang="ts">
import type { ProjectChip } from '../../../utils/projects'

// The projects of the workspace (packages/contracts/openapi/projects.yaml). The chip is in the address, so that "back" returns to it.
const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()

useHead({ title: () => t('projects.title') })

const canView = computed(() => can('projects.view'))
const canAdd = computed(() => canView.value && can('projects.create'))
const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const { filters } = useQueryFilters(['show'] as const)
const chips = Object.keys(projectChips) as ProjectChip[]
const chip = computed<ProjectChip>(() => oneOf(filters.show, chips) ?? 'active')
const list = useProjectList(() => ({ status: projectChips[chip.value] }))
const addTo = computed(() => localePath('/app/projects/new'))
/** What somebody sees first: there may be no project at all. */
const isFirst = computed(() => ['active', 'all'].includes(chip.value))

async function retry(): Promise<void> {
  await list.reload()
  await giveFocusBack()
}
async function more(): Promise<void> {
  const shown = list.items.value.length
  await list.loadMore()
  await nextTick()
  if (isFocusLost()) root.value?.querySelectorAll<HTMLElement>('[data-project-id] a')[shown]?.focus()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <UiPageHeader :title="t('projects.title')">
      <template v-if="canAdd" #actions>
        <UiButton icon="plus" :to="addTo" data-testid="add-project">{{ t('projects.add') }}</UiButton>
      </template>
    </UiPageHeader>
    <SettingsNoAccess v-if="!canView" />
    <template v-else>
      <div role="group" :aria-label="t('projects.chips.label')" class="mb-[18px] flex flex-wrap gap-2">
        <CategoryFilterChip v-for="key in chips" :key="key" :label="t(`projects.chips.${key}`)" :pressed="chip === key" :data-chip="key" @click="filters.show = key === 'active' ? '' : key" />
      </div>
      <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length" skeleton="tiles" @retry="retry">
        <template #empty>
          <UiEmptyState v-if="isFirst" :message="t(canAdd ? 'projects.empty' : 'projects.empty_viewer')" :action-label="canAdd ? t('projects.add') : undefined" :action-to="canAdd ? addTo : undefined" />
          <UiEmptyState v-else :message="t('projects.none_here')" />
        </template>
        <div class="grid gap-[18px] sm:grid-cols-2 lg:gap-[22px] xl:grid-cols-3" data-testid="projects">
          <ProjectCard v-for="project in list.items.value" :key="project.id" :project="project" />
        </div>
        <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="more" />
      </UiAsync>
    </template>
  </div>
</template>
