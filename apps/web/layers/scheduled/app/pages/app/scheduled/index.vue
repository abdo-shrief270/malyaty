<script setup lang="ts">
// What repeats (packages/contracts/openapi/scheduled.yaml): first what waits for somebody to say that it was paid, then
// everything that goes out and comes in, the next one first.
const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const { today } = useExchangeRates()

useHead({ title: () => t('scheduled.title') })

const canView = computed(() => can('scheduled.view'))
const canAdd = computed(() => canView.value && can('scheduled.create') && can('transactions.create'))

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const waiting = useOccurrences(() => ({ filter: { status: 'open', due_on: { to: today.value } } }))
const lists = { outflow: useScheduledItems('outflow'), inflow: useScheduledItems('inflow') }
const all = Object.values(lists)

const isPending = computed(() => all.some((list) => list.pending.value))
const error = computed(() => all.map((list) => list.error.value).find(Boolean) ?? null)
const isEmpty = computed(() => all.every((list) => !list.items.value.length))

async function retry(): Promise<void> {
  await Promise.all([waiting, ...all].filter((list) => list.error.value).map((list) => list.reload()))
  await giveFocusBack()
}

const actions = useOccurrenceActions(async () => {
  await Promise.all([waiting, ...all].map((list) => list.reloadQuietly()))
  // The row somebody used is gone.
  await giveFocusBack()
})
const addTo = computed(() => localePath('/app/scheduled/new'))
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <UiPageHeader :title="t('scheduled.title')">
      <template v-if="canAdd && !isEmpty" #actions>
        <UiButton icon="plus" :to="addTo" data-testid="add-scheduled">{{ t('scheduled.add') }}</UiButton>
      </template>
    </UiPageHeader>

    <SettingsNoAccess v-if="!canView" />
    <UiAsync v-else :pending="isPending" :error="error" :empty="isEmpty" :skeleton-count="5" @retry="retry">
      <template #empty>
        <UiEmptyState :message="t(canAdd ? 'scheduled.empty' : 'scheduled.empty_viewer')" :action-label="canAdd ? t('scheduled.add') : undefined" :action-to="canAdd ? addTo : undefined" />
      </template>
      <div class="flex flex-col gap-[18px] lg:gap-[22px]">
        <UiCard v-if="waiting.items.value.length || waiting.error.value" :title="t('scheduled.waiting.title')" :description="t('scheduled.waiting.text')" data-testid="waiting">
          <UiAsync :pending="waiting.pending.value" :error="waiting.error.value" @retry="retry">
            <UiList>
              <OccurrenceRow v-for="occurrence in waiting.items.value" :key="occurrence.id" :occurrence="occurrence" @confirm="actions.confirm(occurrence)" @skip="actions.skip(occurrence)" />
            </UiList>
            <UiLoadMore :has-more="waiting.hasMore.value" :loading="waiting.loadingMore.value" :error="waiting.moreError.value" @more="waiting.loadMore()" />
          </UiAsync>
        </UiCard>
        <div class="grid items-start gap-[18px] lg:grid-cols-2 lg:gap-[22px]">
          <template v-for="(list, direction) in lists" :key="direction">
            <UiCard v-if="list.items.value.length" :title="t(`scheduled.directions.${direction}`)" :data-testid="`items-${direction}`">
              <UiList><ScheduledRow v-for="item in list.items.value" :key="item.id" :item="item" /></UiList>
              <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="list.loadMore()" />
            </UiCard>
          </template>
        </div>
      </div>
    </UiAsync>
    <OccurrenceDialogs :actions="actions" />
  </div>
</template>
