<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Holding } from '../../../../types/holdings'

// Changes what is known about something, or deletes it when it was added by mistake.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const stillHere = useStillHere()
useHead({ title: () => t('worth.form.edit_title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
const id = String(route.params.id)
const canView = computed(() => can('holdings.view'))
const holding = useRecord<Holding | null>(async () => (canView.value ? (await api.get<ApiData<Holding>>(`/holdings/${id}`)).data : null))
const shown = computed(() => holding.data.value)
const back = computed(() => localePath(`/app/worth/${id}`))
async function retry(): Promise<void> {
  await holding.load()
  await giveFocusBack()
}
async function onSaved(): Promise<void> {
  toasts.success(t('common.saved'))
  await navigateTo(back.value, { replace: true })
}

/** Set before leaving on purpose: what was typed is of something that is gone. */
const isLeaving = ref(false)
const askOpen = ref(false)
const removing = useFormSubmit()
function ask(): void {
  removing.clear()
  askOpen.value = true
}
watch(askOpen, (isOpen) => {
  if (!isOpen && !isLeaving.value) void keepFocusOn('[data-testid="holding-delete"]')
})
async function remove(): Promise<void> {
  const { ok } = await removing.run(async () => {
    try {
      await api.delete(`/holdings/${id}`)
    } catch (cause) {
      if (isGone(cause)) return
      if (isBehind(cause) && stillHere()) {
        await holding.refresh()
        if (isAnswerLost(cause) && isGone(holding.error.value)) return
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  isLeaving.value = true
  askOpen.value = false
  await nextTick()
  toasts.success(t('worth.remove.done'))
  await navigateTo(localePath('/app/worth'), { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="shown ? back : localePath('/app/worth')" :label="shown ? shown.name : t('worth.title')" />
    <UiPageHeader :title="t('worth.form.edit_title')" />
    <SettingsNoAccess v-if="!canView" />
    <UiSkeleton v-else-if="holding.pending.value" shape="form" :count="5" />
    <ContactRecordError v-else-if="!shown && !isLeaving" :error="holding.error.value" :gone="t('worth.gone')" @retry="retry" />
    <template v-else-if="shown && !isLeaving">
      <UiNotice v-if="!shown.can.update" kind="attention" data-testid="no-change">{{ t('worth.no_change') }}</UiNotice>
      <HoldingForm v-else :holding="shown" :reload="holding.refresh" @saved="onSaved" @cancel="navigateTo(back)" />
      <div v-if="shown.can.delete" class="mt-8 flex max-w-xl flex-wrap gap-3 border-t border-line pt-5">
        <UiButton variant="secondary" size="sm" icon="trash" data-testid="holding-delete" @click="ask">{{ t('worth.remove.action') }}</UiButton>
      </div>
    </template>
    <UiConfirmDialog v-model:open="askOpen" :title="t('worth.remove.ask', { name: isolate(shown?.name) })" :message="t('worth.remove.text')" :confirm-label="t('common.delete')" danger :pending="removing.pending.value" :error="removing.error.value" @confirm="remove" />
  </div>
</template>
