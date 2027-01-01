<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Goal } from '../../../../types/goals'

// Changes a goal, puts it in the archive, or deletes it.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const stillHere = useStillHere()
useHead({ title: () => t('goals.form.edit_title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const id = String(route.params.id)
const canView = computed(() => can('goals.view'))
const goal = useRecord<Goal | null>(async () => (canView.value ? (await api.get<ApiData<Goal>>(`/goals/${id}`)).data : null))
const shown = computed(() => goal.data.value)
const back = computed(() => localePath(`/app/goals/${id}`))
async function retry(): Promise<void> {
  await goal.load()
  await giveFocusBack()
}

/** Set before leaving on purpose: what was typed is of a goal that is put away. */
const isLeaving = ref(false)
async function leaveFor(to: string, words: string): Promise<void> {
  isLeaving.value = true
  await nextTick()
  toasts.success(words)
  await navigateTo(to, { replace: true })
}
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
      await (what === 'remove' ? api.delete(`/goals/${id}`) : api.patch(`/goals/${id}`, { is_archived: true }))
    } catch (cause) {
      if (what === 'remove' && isGone(cause)) return
      if (isBehind(cause) && stillHere()) {
        await goal.refresh()
        if (isAnswerLost(cause) && (what === 'remove' ? isGone(goal.error.value) : shown.value?.status === 'archived')) return
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  asking.value = null
  await leaveFor(localePath('/app/goals'), t(what === 'remove' ? 'goals.remove.done' : 'goals.archive.done'))
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="shown ? back : localePath('/app/goals')" :label="shown ? shown.name : t('goals.title')" />
    <UiPageHeader :title="t('goals.form.edit_title')" />
    <SettingsNoAccess v-if="!canView" />
    <UiSkeleton v-else-if="goal.pending.value" shape="form" :count="4" />
    <ContactRecordError v-else-if="!shown && !isLeaving" :error="goal.error.value" :gone="t('goals.gone')" @retry="retry" />
    <template v-else-if="shown && !isLeaving">
      <UiNotice v-if="!shown.can.update" kind="attention" data-testid="no-change">{{ t('goals.no_change') }}</UiNotice>
      <GoalForm v-else :goal="shown" :reload="goal.refresh" @saved="onSaved" @cancel="navigateTo(back)" />
      <div v-if="(shown.can.update && shown.status !== 'archived') || shown.can.delete" class="mt-8 flex max-w-xl flex-wrap gap-3 border-t border-line pt-5">
        <UiButton v-if="shown.can.update && shown.status !== 'archived'" variant="secondary" size="sm" icon="archive" data-testid="goal-archive" @click="ask('archive')">{{ t('goals.archive.action') }}</UiButton>
        <UiButton v-if="shown.can.delete" variant="secondary" size="sm" icon="trash" data-testid="goal-delete" @click="ask('remove')">{{ t('goals.remove.action') }}</UiButton>
      </div>
    </template>
    <UiConfirmDialog
      :open="asking !== null"
      :title="t(asking === 'archive' ? 'goals.archive.ask' : 'goals.remove.ask', { name: isolate(shown?.name) })"
      :message="t(asking === 'archive' ? 'goals.archive.text' : 'goals.remove.text')"
      :confirm-label="t(asking === 'archive' ? 'goals.archive.action' : 'common.delete')"
      :danger="asking !== 'archive'"
      :pending="acting.pending.value"
      :error="acting.error.value"
      @update:open="(isOpen) => !isOpen && (asking = null)"
      @confirm="act"
    />
  </div>
</template>
