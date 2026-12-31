<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Milestone, ProjectWithMilestones } from '../types/projects'

// The stages of a project: what each is worth, and whether the client was asked for it and paid. What somebody may do with
// one is in its `can`.
//
//   refresh   asks for the project again after a change: its amounts follow the stages
const props = defineProps<{ project: ProjectWithMilestones; refresh: () => Promise<void> }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const describe = useApiErrorMessage()
const stillHere = useStillHere()
const { invoiceName, money } = useWorkText()
// The stage itself refuses to be asked for twice.
const sender = useOncePost({ statusSaysIt: true })

const day = (date: string): string => formatDate(date, locale.value)
const pathOf = (stage: Milestone): string => `/projects/${props.project.id}/milestones/${stage.id}`

function captionOf(stage: Milestone): string {
  const { invoice, due_on: dueOn, status } = stage
  if (invoice) return invoice.due_on && ['sent', 'partial'].includes(invoice.status) ? t('work.due_on', { date: day(invoice.due_on) }) : ''
  if (!dueOn) return ''
  if (status === 'planned') return t('projects.stage.planned_for', { date: day(dueOn) })
  if (status === 'due') return t(stage.is_overdue ? 'work.was_due_on' : 'work.due_on', { date: day(dueOn) })
  return day(dueOn)
}
function statusOf(stage: Milestone): { text: string; class: string } | null {
  if (stage.status === 'paid') return { text: t('projects.stage.statuses.paid'), class: 'text-positive' }
  if (stage.status === 'invoiced') return { text: t('projects.stage.statuses.invoiced'), class: 'text-primary-strong' }
  if (stage.status === 'due') return stage.is_overdue ? { text: t('projects.stage.statuses.late'), class: 'text-attention' } : { text: t('projects.stage.statuses.due'), class: 'text-ink' }
  return stage.invoice ? { text: t('projects.stage.statuses.draft'), class: 'text-muted' } : null
}
const circles: Record<Milestone['status'], string> = { paid: 'bg-positive text-white', invoiced: 'bg-primary-soft text-primary-strong', due: 'bg-primary-soft text-primary-strong', planned: 'bg-ground text-muted' }

// --- a stage changes --------------------------------------------------------------------------------------------------------
const running = ref<string | null>(null)
async function act(stage: Milestone, what: 'due' | 'undo'): Promise<void> {
  if (running.value) return
  running.value = stage.id
  const giveBack = rowPlace('data-milestone-id', stage.id, '[data-testid="add-stage"]')
  const wanted = what === 'due' ? 'due' : 'planned'
  const words = { due: t('projects.stage.done', { name: isolate(props.project.contact.name), amount: money(stage.amount) }), undo: t('projects.stage.undone') }
  try {
    await (what === 'due' ? sender.post<ApiData<Milestone>>(`${pathOf(stage)}/due`) : api.post<ApiData<Milestone>>(`${pathOf(stage)}/undo`))
    if (!stillHere()) return
    toasts.success(words[what])
    await props.refresh()
  } catch (cause) {
    if (!stillHere()) return
    if (isBehind(cause)) await props.refresh()
    if (!stillHere()) return
    // It is as it was wanted, by this or by somebody else.
    if (isAnswerLost(cause) && props.project.milestones.find((item) => item.id === stage.id)?.status === wanted) toasts.success(words[what])
    else toasts.error(describe(cause))
  } finally {
    running.value = null
    if (stillHere()) await giveBack()
  }
}

const formOpen = ref(false)
const formFor = ref<string | null>(null)
const edited = computed(() => props.project.milestones.find((stage) => stage.id === formFor.value) ?? null)
function openForm(stage: Milestone | null): void {
  formFor.value = stage?.id ?? null
  formOpen.value = true
}
watch(formOpen, (isOpen) => {
  if (!isOpen) void keepFocus('[data-testid="add-stage"]')
})
async function onSaved(): Promise<void> {
  toasts.success(t(formFor.value ? 'common.saved' : 'projects.stage.added'))
  await props.refresh()
}

const askOpen = ref(false)
const asked = shallowRef<Milestone | null>(null)
const removing = useFormSubmit()
function ask(): void {
  asked.value = edited.value
  formOpen.value = false
  removing.clear()
  askOpen.value = true
}
watch(askOpen, (isOpen) => {
  if (!isOpen) void keepFocus('[data-testid="add-stage"]')
})
async function remove(): Promise<void> {
  const stage = asked.value
  if (!stage) return
  const { ok } = await removing.run(async () => {
    try {
      await api.delete(pathOf(stage))
    } catch (cause) {
      if (isGone(cause)) return
      if (isBehind(cause) && stillHere()) {
        await props.refresh()
        if (isAnswerLost(cause) && !props.project.milestones.some((item) => item.id === stage.id)) return
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  askOpen.value = false
  toasts.success(t('projects.stage.removed'))
  await props.refresh()
}
</script>

<template>
  <UiCard :title="t('projects.stage.list')" data-testid="stages">
    <template v-if="project.can.update" #action>
      <UiButton variant="link" class="-my-1" data-testid="add-stage" @click="openForm(null)">{{ t('projects.stage.add_title') }}</UiButton>
    </template>
    <UiEmptyState v-if="!project.milestones.length" :message="t(project.can.update ? 'projects.stage.empty' : 'projects.stage.empty_viewer')" />
    <UiList v-else>
      <UiListRow v-for="stage in project.milestones" :key="stage.id" :data-milestone-id="stage.id">
        <template #start>
          <span class="inline-flex size-10 items-center justify-center rounded-full" :class="circles[stage.status]" aria-hidden="true"><UiIcon :name="milestoneIcon(stage)" :size="18" /></span>
        </template>
        <template #title>
          <button v-if="stage.can.update || stage.can.delete" type="button" class="-my-2 inline-flex min-h-11 items-center text-start break-words hover:text-primary" data-testid="stage-open" @click="openForm(stage)">
            <bdi>{{ stage.title }}</bdi>
          </button>
          <bdi v-else>{{ stage.title }}</bdi>
        </template>
        <template v-if="captionOf(stage) || stage.invoice" #caption>
          <NuxtLink v-if="stage.invoice" :to="localePath(`/app/invoices/${stage.invoice.id}`)" class="touch-area text-primary hover:underline" data-testid="stage-invoice">{{ invoiceName(stage.invoice) }}</NuxtLink>
          <template v-if="stage.invoice && captionOf(stage)"> · </template>{{ captionOf(stage) }}
        </template>
        <template #end>
          <div class="flex flex-col items-end gap-1">
            <UiMoney v-bind="stage.amount" class="text-amount text-ink" />
            <span v-if="statusOf(stage)" class="text-caption font-semibold" :class="statusOf(stage)!.class" data-testid="stage-status">{{ statusOf(stage)!.text }}</span>
            <span v-if="stage.status === 'due' && stage.paid.amount" class="text-caption text-muted">{{ t('projects.stage.part_paid', { amount: money(stage.paid) }) }}</span>
            <div class="flex flex-wrap justify-end gap-2">
              <UiButton v-if="stage.can.mark_due" variant="secondary" size="sm" :loading="running === stage.id" :disabled="!!running" :aria-label="t('work.action_of', { action: t('projects.stage.it_is_done'), name: isolate(stage.title) })" data-testid="stage-done" @click="act(stage, 'due')">{{ t('projects.stage.it_is_done') }}</UiButton>
              <UiButton v-if="stage.can.undo" variant="secondary" size="sm" :loading="running === stage.id" :disabled="!!running" :aria-label="t('work.action_of', { action: t('projects.stage.undo'), name: isolate(stage.title) })" data-testid="stage-undo" @click="act(stage, 'undo')">{{ t('projects.stage.undo') }}</UiButton>
              <UiButton v-if="stage.status === 'due' && stage.due_id && can('dues.view')" variant="secondary" size="sm" :to="localePath(`/app/dues/${stage.due_id}`)" data-testid="stage-payments">{{ t('projects.stage.payments') }}</UiButton>
            </div>
          </div>
        </template>
      </UiListRow>
    </UiList>
    <MilestoneDialog v-model:open="formOpen" :project-id="project.id" :currency="project.currency" :milestone="edited" :reload="refresh" @saved="onSaved" @remove="ask" />
    <UiConfirmDialog v-model:open="askOpen" :title="t('projects.stage.remove_title', { title: isolate(asked?.title) })" :message="t('projects.stage.remove_text')" :confirm-label="t('common.delete')" danger :pending="removing.pending.value" :error="removing.error.value" @confirm="remove" />
  </UiCard>
</template>
