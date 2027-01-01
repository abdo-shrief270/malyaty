<script setup lang="ts">
// What the member was told in this workspace (packages/contracts/openapi/notifications.yaml): today's first, then the rest.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const { current } = useWorkspaces()
const { items, pending, error, hasMore, loadingMore, moreError, loadMore, reload, unread, read, readAll, readingAll } = useNotifications()

useHead({ title: () => t('notifications.title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

// Counted again with every change of the list, so that a page that stays open does not call yesterday today.
const days = computed(() => noticeDays(current.value?.timezone, locale.value, items.value && new Date()))
const groups = computed(() =>
  [
    { key: 'today', items: items.value.filter((item) => days.value.isToday(item.created_at)) },
    { key: 'earlier', items: items.value.filter((item) => !days.value.isToday(item.created_at)) },
  ].filter((group) => group.items.length),
)

async function markAll(): Promise<void> {
  await readAll()
  // The button goes away with the last one.
  await giveFocusBack()
}
async function retry(): Promise<void> {
  await reload()
  await giveFocusBack()
}
const settings = computed(() => localePath('/app/settings/notifications'))
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <UiPageHeader :title="t('notifications.title')">
      <template #actions>
        <UiButton v-if="unread && items.length" variant="secondary" icon="check-check" :loading="readingAll" data-testid="read-all" @click="markAll">{{ t('notifications.read_all') }}</UiButton>
        <UiIconButton icon="settings" :label="t('notifications.preferences.action')" :to="settings" data-testid="to-preferences" />
      </template>
    </UiPageHeader>

    <div class="flex flex-col gap-[18px] lg:gap-[22px]">
      <PushOffer />
      <UiAsync :pending="pending" :error="error" :empty="!items.length" :skeleton-count="5" @retry="retry">
        <template #empty>
          <UiEmptyState :message="t('notifications.empty')" :action-label="t('notifications.preferences.action')" action-icon="settings" :action-to="settings" />
        </template>
        <div class="flex flex-col gap-[18px] lg:gap-[22px]">
          <UiCard v-for="group in groups" :key="group.key" :title="t(`notifications.${group.key}`)" :data-testid="`notifications-${group.key}`">
            <UiList>
              <NotificationRow v-for="item in group.items" :key="item.id" :notification="item" :when="days.label(item.created_at, t('notifications.yesterday'))" @read="read(item)" />
            </UiList>
          </UiCard>
          <UiLoadMore :has-more="hasMore" :loading="loadingMore" :error="moreError" @more="loadMore()" />
        </div>
      </UiAsync>
    </div>
  </div>
</template>
