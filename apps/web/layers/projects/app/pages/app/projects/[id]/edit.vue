<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { ProjectWithMilestones } from '../../../../types/projects'

// Changes a project, or deletes one that nothing belongs to yet.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const stillHere = useStillHere()

useHead({ title: () => t('projects.form.edit_title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const id = String(route.params.id)
const canView = computed(() => can('projects.view'))
const project = useRecord<ProjectWithMilestones | null>(async () => (canView.value ? (await api.get<ApiData<ProjectWithMilestones>>(`/projects/${id}`)).data : null))
const shown = computed(() => project.data.value)
const back = computed(() => localePath(`/app/projects/${id}`))

async function onSaved(): Promise<void> {
  toasts.success(t('common.saved'))
  await navigateTo(back.value, { replace: true })
}
async function retry(): Promise<void> {
  await project.load()
  await giveFocusBack()
}

const askOpen = ref(false)
/** What was typed is of a project that is going away. */
const isRemoved = ref(false)
const removing = useFormSubmit()
watch(askOpen, (isOpen) => {
  removing.clear()
  if (!isOpen) void giveFocusBack()
})
async function remove(): Promise<void> {
  const { ok } = await removing.run(async () => {
    try {
      await api.delete(`/projects/${id}`)
    } catch (cause) {
      // Somebody else deleted it: that is what was wanted.
      if (isGone(cause)) return
      if (isAnswerLost(cause) && stillHere()) {
        await project.refresh()
        if (isGone(project.error.value)) return
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  askOpen.value = false
  isRemoved.value = true
  await nextTick()
  toasts.success(t('projects.remove.done'))
  await navigateTo(localePath('/app/projects'), { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="shown ? back : localePath('/app/projects')" :label="shown ? shown.name : t('projects.title')" />
    <UiPageHeader :title="t('projects.form.edit_title')" />
    <SettingsNoAccess v-if="!canView" />
    <UiSkeleton v-else-if="project.pending.value" shape="form" :count="5" />
    <ContactRecordError v-else-if="!shown && !isRemoved" :error="project.error.value" :gone="t('projects.gone')" @retry="retry" />
    <template v-else-if="shown && !isRemoved">
      <UiNotice v-if="!shown.can.update" kind="attention" data-testid="no-change">{{ t('projects.no_change') }}</UiNotice>
      <ProjectForm v-else :project="shown" :reload="project.refresh" @saved="onSaved" @cancel="navigateTo(back)" />
      <div v-if="shown.can.delete" class="mt-8 max-w-xl border-t border-line pt-5">
        <UiButton variant="secondary" size="sm" icon="trash" data-testid="project-delete" @click="askOpen = true">{{ t('projects.remove.action') }}</UiButton>
      </div>
    </template>
    <UiConfirmDialog v-model:open="askOpen" :title="t('projects.remove.title', { title: isolate(shown?.name) })" :message="t('projects.remove.text')" :confirm-label="t('common.delete')" danger :pending="removing.pending.value" :error="removing.error.value" @confirm="remove" />
  </div>
</template>
