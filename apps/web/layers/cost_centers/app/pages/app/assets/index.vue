<script setup lang="ts">
import type { ApiPage } from '~/types/api'
import type { CostCenter } from '../../../types/cost-centers'

// The cars and other things that cost money to run. With only one, this is its page. `?show=all` is the list all the same, and
// `?show=archived` the ones that are put away. `?log=1` opens "Fuel or odometer", for the quick action of the home page.
const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { km } = useAssetText()

const canView = computed(() => can('cost_centers.view'))
const canAdd = computed(() => canView.value && can('cost_centers.create'))
const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const { filters } = useQueryFilters(['show', 'log'] as const)
const isArchive = computed(() => filters.show === 'archived')
const list = withQuietReload(
  useCursorList<CostCenter>(
    (cursor) => (canView.value ? api.get<ApiPage<CostCenter>>('/cost-centers', { query: { cursor, limit: 50, filter: { is_archived: String(isArchive.value) } } }) : Promise.resolve({ data: [], meta: { next_cursor: null } })),
    { watch: [isArchive] },
  ),
)
const items = computed(() => list.items.value)
const alone = computed(() => (!filters.show && !list.pending.value && !list.error.value && !list.hasMore.value && items.value.length === 1 ? items.value[0]! : null))
useHead({ title: () => alone.value?.name ?? t(isArchive.value ? 'cost_centers.archive.title' : 'cost_centers.title') })

async function retry(): Promise<void> {
  await list.reload()
  await giveFocusBack()
}
async function more(): Promise<void> {
  const shown = items.value.length
  await list.loadMore()
  await nextTick()
  if (isFocusLost()) root.value?.querySelectorAll<HTMLElement>('[data-asset-id] a')[shown]?.focus()
}
const about = ({ model, plate }: CostCenter): string => [model, plate].filter(Boolean).join(' · ')

// --- fuel or odometer, for one of several -----------------------------------------------------------------------------------
const logOpen = ref(false)
/** Fuel is for cars; without any, for whatever there is. */
const choices = computed(() => {
  const cars = items.value.filter((one) => one.type === 'vehicle')
  return cars.length ? cars : items.value
})
watch(
  () => filters.log === '1' && !list.pending.value && !list.error.value && !alone.value,
  (isAsked) => {
    if (!isAsked) return
    filters.log = ''
    if (canAdd.value && choices.value.length) logOpen.value = true
  },
  { immediate: true },
)
watch(logOpen, (isOpen) => {
  if (!isOpen) void keepFocusOn('[data-testid="add-asset"]')
})
const onLogged = (one: CostCenter): void => void navigateTo(localePath(`/app/assets/${one.id}`))
</script>

<template>
  <AssetView v-if="alone" :id="alone.id" :key="alone.id" alone />
  <div v-else ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="isArchive" :to="localePath('/app/assets')" :label="t('cost_centers.title')" />
    <UiPageHeader :title="t(isArchive ? 'cost_centers.archive.title' : 'cost_centers.title')">
      <template v-if="canAdd && !isArchive && items.length" #actions>
        <UiButton icon="plus" :to="localePath('/app/assets/new')" data-testid="add-asset">{{ t('cost_centers.add') }}</UiButton>
      </template>
    </UiPageHeader>
    <SettingsNoAccess v-if="!canView" />
    <template v-else>
      <UiAsync :pending="list.pending.value" :error="items.length ? null : list.error.value" :empty="!items.length" @retry="retry">
        <template #empty>
          <UiEmptyState v-if="isArchive" :message="t('cost_centers.archive.empty')" />
          <UiEmptyState v-else :message="t(canAdd ? 'cost_centers.empty' : 'cost_centers.empty_viewer')" :action-label="canAdd ? t('cost_centers.add') : undefined" :action-to="canAdd ? localePath('/app/assets/new') : undefined" />
        </template>
        <UiNotice v-if="list.error.value" kind="attention" class="mb-4" data-testid="stale">
          {{ t('contacts.stale') }}
          <template #action><UiButton variant="secondary" size="sm" @click="list.reloadQuietly()">{{ t('states.retry') }}</UiButton></template>
        </UiNotice>
        <UiCard>
          <UiList data-testid="assets">
            <UiListRow v-for="one in items" :key="one.id" class="relative" :data-asset-id="one.id">
              <template #start>
                <span class="inline-flex size-10 items-center justify-center rounded-full bg-ground text-primary-strong" aria-hidden="true"><UiIcon :name="costCenterIcon(one.type)" :size="20" /></span>
              </template>
              <template #title>
                <NuxtLink :to="localePath(`/app/assets/${one.id}`)" class="after:absolute after:inset-0 after:rounded-nav hover:text-primary focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ one.name }}</bdi></NuxtLink>
              </template>
              <template #caption>{{ t(`cost_centers.types.${one.type}`) }}<template v-if="about(one)"> · <bdi>{{ about(one) }}</bdi></template></template>
              <template v-if="one.odometer" #end><span class="text-body text-muted">{{ km(one.odometer.value) }}</span></template>
            </UiListRow>
          </UiList>
        </UiCard>
        <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="more" />
      </UiAsync>
      <p v-if="!isArchive && !list.pending.value" class="mt-5">
        <NuxtLink :to="localePath('/app/assets?show=archived')" class="inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="to-archive">{{ t('cost_centers.archive.title') }}</NuxtLink>
      </p>
      <AssetLogDialog v-model:open="logOpen" :choices="choices" @saved="onLogged" @behind="list.reloadQuietly()" />
    </template>
  </div>
</template>
