<script setup lang="ts">
import type { Goal, GoalStatus } from '../../../types/goals'

// The goals of the workspace. The archived ones have their own address. `?put=1` opens the note that money was put aside, for the
// quick action of the home page.
const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const toasts = useToasts()
const { isReached } = useGoalText()
useHead({ title: () => t('goals.title') })

const canView = computed(() => can('goals.view'))
const canAdd = computed(() => canView.value && can('goals.create'))
const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const { filters } = useQueryFilters(['show', 'put'] as const)
const isArchive = computed(() => filters.show === 'archived')
const statuses = computed<GoalStatus[]>(() => (isArchive.value ? ['archived'] : ['active', 'reached']))
const list = useGoalList(() => statuses.value)
const choices = computed(() => list.items.value.filter((goal) => goal.can.contribute && !isReached(goal)))

async function retry(): Promise<void> {
  await list.reload()
  await giveFocusBack()
}
async function more(): Promise<void> {
  const shown = list.items.value.length
  await list.loadMore()
  await nextTick()
  if (isFocusLost()) root.value?.querySelectorAll<HTMLElement>('[data-goal-id] a')[shown]?.focus()
}

// --- money is put aside ---------------------------------------------------------------------------------------------------
const putOpen = ref(false)
const putFor = ref<string | null>(null)
const chosen = computed(() => list.items.value.find((goal) => goal.id === putFor.value) ?? null)
function put(goal: Goal | null): void {
  putFor.value = goal?.id ?? null
  putOpen.value = true
}
watch(
  () => filters.put === '1' && !list.pending.value,
  (isAsked) => {
    if (!isAsked) return
    filters.put = ''
    if (choices.value.length) put(null)
  },
  { immediate: true },
)
watch(putOpen, (isOpen) => {
  if (!isOpen) void keepFocusOn(...(putFor.value ? [`[data-goal-id="${putFor.value}"] :is([data-testid="put-aside"], a)`] : []), '[data-testid="add-goal"]')
})
function onSaved(goal: Goal): void {
  list.items.value = list.items.value.map((item) => (item.id === goal.id ? goal : item))
  toasts.success(isReached(goal) ? t('goals.put.reached', { name: isolate(goal.name) }) : t('goals.put.done', { name: isolate(goal.name) }))
  void list.reloadQuietly()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="isArchive" :to="localePath('/app/goals')" :label="t('goals.title')" />
    <UiPageHeader :title="t(isArchive ? 'goals.archive.title' : 'goals.title')">
      <template v-if="canAdd && !isArchive" #actions>
        <UiButton icon="plus" :to="localePath('/app/goals/new')" data-testid="add-goal">{{ t('goals.add') }}</UiButton>
      </template>
    </UiPageHeader>
    <SettingsNoAccess v-if="!canView" />
    <template v-else>
      <UiAsync :pending="list.pending.value" :error="list.items.value.length ? null : list.error.value" :empty="!list.items.value.length" skeleton="tiles" @retry="retry">
        <template #empty>
          <UiEmptyState v-if="isArchive" :message="t('goals.archive.empty')" />
          <UiEmptyState v-else :message="t(canAdd ? 'goals.empty' : 'goals.empty_viewer')" :action-label="canAdd ? t('goals.add') : undefined" :action-to="canAdd ? localePath('/app/goals/new') : undefined" />
        </template>
        <UiNotice v-if="list.error.value" kind="attention" class="mb-4" data-testid="stale">
          {{ t('contacts.stale') }}
          <template #action><UiButton variant="secondary" size="sm" @click="list.reloadQuietly()">{{ t('states.retry') }}</UiButton></template>
        </UiNotice>
        <div class="grid items-start gap-4 sm:grid-cols-2 xl:grid-cols-3" data-testid="goals">
          <GoalCard v-for="goal in list.items.value" :key="goal.id" :goal="goal" @put="put(goal)" />
        </div>
        <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="more" />
      </UiAsync>
      <p v-if="!isArchive && !list.pending.value" class="mt-5">
        <NuxtLink :to="localePath('/app/goals?show=archived')" class="inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="to-archive">{{ t('goals.archive.title') }}</NuxtLink>
      </p>
      <GoalContributionDialog v-model:open="putOpen" :goal="chosen" :goals="choices" @saved="onSaved" @behind="list.reloadQuietly()" />
    </template>
  </div>
</template>
