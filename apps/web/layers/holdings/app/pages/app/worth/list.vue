<script setup lang="ts">
// What is owned, one by one: all of it or of one type (`?type=`), or what was sold or came to its end (`?show=archived`).
const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()

const canView = computed(() => can('holdings.view'))
const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
const { filters } = useQueryFilters(['type', 'show'] as const)
const type = computed(() => (isHoldingType(filters.type) ? filters.type : undefined))
const isArchived = computed(() => filters.show === 'archived')
const title = computed(() => (isArchived.value ? t('worth.list.ended') : type.value ? t(`worth.types_many.${type.value}`) : t('worth.list.all')))
useHead({ title })
const list = useHoldingList(() => ({ type: type.value, isArchived: isArchived.value }))

async function retry(): Promise<void> {
  await list.reload()
  await giveFocusBack()
}
async function more(): Promise<void> {
  const shown = list.items.value.length
  await list.loadMore()
  await nextTick()
  if (isFocusLost()) root.value?.querySelectorAll<HTMLElement>('[data-holding-id] a')[shown]?.focus()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="localePath('/app/worth')" :label="t('worth.title')" />
    <UiPageHeader :title="title" />
    <SettingsNoAccess v-if="!canView" />
    <UiCard v-else as="div">
      <UiAsync :pending="list.pending.value" :error="list.items.value.length ? null : list.error.value" :empty="!list.items.value.length" :empty-message="t(isArchived ? 'worth.list.ended_empty' : 'worth.list.empty')" @retry="retry">
        <UiList data-testid="holdings"><HoldingRow v-for="holding in list.items.value" :key="holding.id" :holding="holding" /></UiList>
        <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="more" />
      </UiAsync>
    </UiCard>
  </div>
</template>
