<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { CostCenter } from '../../../../types/cost-centers'

// Changes a car or another thing, puts it in the archive, or deletes it.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const stillHere = useStillHere()

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const id = String(route.params.id)
const canView = computed(() => can('cost_centers.view'))
const record = useRecord<CostCenter | null>(async () => (canView.value ? (await api.get<ApiData<CostCenter>>(`/cost-centers/${id}`)).data : null))
const shown = computed(() => record.data.value)
useHead({ title: () => t('cost_centers.form.edit_title', { name: shown.value?.name ?? '' }) })
const back = computed(() => localePath(`/app/assets/${id}`))
async function retry(): Promise<void> {
  await record.load()
  await giveFocusBack()
}

/** Set before leaving on purpose: what was typed is of something that is put away. */
const isLeaving = ref(false)
async function onSaved(): Promise<void> {
  toasts.success(t('common.saved'))
  await navigateTo(back.value, { replace: true })
}

const asking = ref<'archive' | 'remove' | null>(null)
const acting = useFormSubmit()
function ask(what: 'archive' | 'remove'): void {
  acting.clear()
  asking.value = what
}
watch(asking, (what) => {
  if (!what) void giveFocusBack()
})
async function act(): Promise<void> {
  const what = asking.value
  if (!what) return
  const { ok } = await acting.run(async () => {
    try {
      await (what === 'remove' ? api.delete(`/cost-centers/${id}`) : api.patch(`/cost-centers/${id}`, { is_archived: true }))
    } catch (cause) {
      if (what === 'remove' && isGone(cause)) return
      if (isBehind(cause) && stillHere()) {
        await record.refresh()
        if (isAnswerLost(cause) && (what === 'remove' ? isGone(record.error.value) : shown.value?.is_archived)) return
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  isLeaving.value = true
  asking.value = null
  await nextTick()
  toasts.success(t(what === 'remove' ? 'cost_centers.remove.done' : 'cost_centers.archive.done'))
  await navigateTo(localePath('/app/assets'), { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="shown ? back : localePath('/app/assets')" :label="shown ? shown.name : t('cost_centers.title')" />
    <UiPageHeader :title="t('common.edit')" />
    <SettingsNoAccess v-if="!canView" />
    <UiSkeleton v-else-if="record.pending.value" shape="form" :count="4" />
    <ContactRecordError v-else-if="!shown && !isLeaving" :error="record.error.value" :gone="t('cost_centers.gone')" @retry="retry" />
    <template v-else-if="shown && !isLeaving">
      <UiNotice v-if="!shown.can.update" kind="attention" data-testid="no-change">{{ t('cost_centers.no_change') }}</UiNotice>
      <AssetForm v-else :cost-center="shown" :reload="record.refresh" @saved="onSaved" @cancel="navigateTo(back)" />
      <div v-if="(shown.can.update && !shown.is_archived) || shown.can.delete" class="mt-8 flex max-w-xl flex-wrap gap-3 border-t border-line pt-5">
        <UiButton v-if="shown.can.update && !shown.is_archived" variant="secondary" size="sm" icon="archive" data-testid="asset-archive" @click="ask('archive')">{{ t('cost_centers.archive.action') }}</UiButton>
        <UiButton v-if="shown.can.delete" variant="secondary" size="sm" icon="trash" data-testid="asset-delete" @click="ask('remove')">{{ t('common.delete') }}</UiButton>
      </div>
    </template>
    <UiConfirmDialog
      :open="asking !== null"
      :title="t(asking === 'archive' ? 'cost_centers.archive.ask' : 'cost_centers.remove.ask', { name: isolate(shown?.name) })"
      :message="t(asking === 'archive' ? 'cost_centers.archive.text' : 'cost_centers.remove.text')"
      :confirm-label="t(asking === 'archive' ? 'cost_centers.archive.action' : 'common.delete')"
      :danger="asking !== 'archive'"
      :pending="acting.pending.value"
      :error="acting.error.value"
      @update:open="(isOpen) => !isOpen && (asking = null)"
      @confirm="act"
    />
  </div>
</template>
