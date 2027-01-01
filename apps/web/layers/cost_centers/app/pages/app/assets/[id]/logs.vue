<script setup lang="ts">
import type { ApiData, ApiPage } from '~/types/api'
import type { AssetLog, CostCenter } from '../../../../types/cost-centers'

// Everything that was written down about the fuel and the odometer of a car, the latest day first.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()

const id = String(route.params.id)
const canView = computed(() => can('cost_centers.view'))
const record = useRecord<CostCenter | null>(async () => (canView.value ? (await api.get<ApiData<CostCenter>>(`/cost-centers/${id}`)).data : null))
const one = computed(() => record.data.value)
const list = withQuietReload(
  useCursorList<AssetLog>((cursor) => (canView.value ? api.get<ApiPage<AssetLog>>(`/cost-centers/${id}/logs`, { query: { cursor, limit: 25 } }) : Promise.resolve({ data: [], meta: { next_cursor: null } }))),
)
useHead({ title: () => t('cost_centers.log.all') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(): Promise<void> {
  await Promise.all([record.load(), list.reload()])
  await giveFocusBack()
}
const refresh = async (): Promise<void> => void (await Promise.all([record.refresh(), list.reloadQuietly()]))
async function more(): Promise<void> {
  const shown = list.items.value.length
  await list.loadMore()
  await nextTick()
  if (isFocusLost()) root.value?.querySelectorAll<HTMLElement>('[data-log-id]')[shown]?.querySelector<HTMLElement>('button')?.focus()
}

const mayLog = computed(() => can('cost_centers.create') && !!one.value && !one.value.is_archived)
const logOpen = ref(false)
watch(logOpen, (isOpen) => {
  if (!isOpen) void keepFocusOn('[data-testid="add-log"]')
})
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="localePath(one ? `/app/assets/${id}` : '/app/assets')" :label="one?.name ?? t('cost_centers.title')" />
    <UiPageHeader :title="t('cost_centers.log.all')">
      <template v-if="mayLog" #actions>
        <UiButton icon="fuel" data-testid="add-log" @click="logOpen = true">{{ t('cost_centers.log.action') }}</UiButton>
      </template>
    </UiPageHeader>
    <SettingsNoAccess v-if="!canView" />
    <UiSkeleton v-else-if="record.pending.value" shape="rows" :count="5" />
    <ContactRecordError v-else-if="!one" :error="record.error.value" :gone="t('cost_centers.gone')" @retry="retry" />
    <template v-else>
      <UiNotice v-if="record.stale.value || (list.error.value && list.items.value.length)" kind="attention" class="mb-4" data-testid="stale">
        {{ t('contacts.stale') }}
        <template #action><UiButton variant="secondary" size="sm" @click="refresh">{{ t('states.retry') }}</UiButton></template>
      </UiNotice>
      <UiCard data-testid="logs">
        <UiAsync :pending="list.pending.value" :error="list.items.value.length ? null : list.error.value" :empty="!list.items.value.length" :empty-message="t('cost_centers.log.empty_all')" @retry="retry">
          <AssetLogList :cost-center="one" :logs="list.items.value" :refresh="refresh" detailed />
          <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="more" />
        </UiAsync>
      </UiCard>
      <AssetLogDialog v-model:open="logOpen" :cost-center="one" :full-before="list.items.value.find((log) => log.fuel_liters)?.is_full_tank ?? true" @saved="refresh" @behind="refresh" />
    </template>
  </div>
</template>
