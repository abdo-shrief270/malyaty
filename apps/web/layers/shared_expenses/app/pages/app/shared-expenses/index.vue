<script setup lang="ts">
import type { ApiPage } from '~/types/api'
import type { SharedExpense } from '../../../types/splits'

// Costs that were split (packages/contracts/openapi/shared_expenses.yaml), the newest first. The chip is in the address, so that
// "back" returns to it.
const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()

useHead({ title: () => t('splits.title') })

const canView = computed(() => ['shared_expenses.view', 'transactions.view', 'dues.view'].every(can))
const canAdd = computed(() => canView.value && can('shared_expenses.create') && can('dues.create') && can('transactions.create'))
const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const { filters } = useQueryFilters(['show'] as const)
const chips = ['all', 'open', 'settled'] as const
const chip = computed(() => oneOf(filters.show, chips) ?? 'all')
const list = useCursorList<SharedExpense>(
  (cursor) =>
    canView.value
      ? api.get<ApiPage<SharedExpense>>('/shared-expenses', { query: { cursor, limit: 25, filter: { status: chip.value === 'all' ? undefined : chip.value } } })
      : Promise.resolve({ data: [], meta: { next_cursor: null } }),
  { watch: [chip] },
)
const addTo = computed(() => localePath('/app/shared-expenses/new'))

async function retry(): Promise<void> {
  await list.reload()
  await giveFocusBack()
}
async function more(): Promise<void> {
  const shown = list.items.value.length
  await list.loadMore()
  await nextTick()
  if (isFocusLost()) root.value?.querySelectorAll<HTMLElement>('[data-split-id] a')[shown]?.focus()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <UiPageHeader :title="t('splits.title')">
      <template v-if="canAdd" #actions><UiButton icon="plus" :to="addTo" data-testid="add-split">{{ t('splits.add') }}</UiButton></template>
    </UiPageHeader>
    <SettingsNoAccess v-if="!canView" />
    <template v-else>
      <div role="group" :aria-label="t('splits.chips.label')" class="mb-[18px] flex flex-wrap gap-2">
        <CategoryFilterChip v-for="key in chips" :key="key" :label="t(`splits.chips.${key}`)" :pressed="chip === key" :data-chip="key" @click="filters.show = key === 'all' ? '' : key" />
      </div>
      <UiCard as="div">
        <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length" :skeleton-count="5" @retry="retry">
          <template #empty>
            <p v-if="chip !== 'all'" role="status" class="text-body text-muted">{{ t(`splits.empty.${chip}`) }}</p>
            <UiEmptyState v-else :message="t(canAdd ? 'splits.empty.add' : 'splits.empty.all')" :action-label="canAdd ? t('splits.add') : undefined" :action-to="canAdd ? addTo : undefined" />
          </template>
          <UiList data-testid="splits"><SplitRow v-for="split in list.items.value" :key="split.id" :split="split" /></UiList>
          <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="more" />
        </UiAsync>
      </UiCard>
    </template>
  </div>
</template>
