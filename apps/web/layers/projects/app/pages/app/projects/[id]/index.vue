<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Profitability, ProjectWithMilestones } from '../../../../types/projects'

// One project: what it earned, its stages, its hours and what was spent on it. The parts of other modules are there only for
// who may see them, which `can` says.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { counted, duration, money } = useWorkText()

const id = String(route.params.id)
const canView = computed(() => can('projects.view'))
const seesMoney = computed(() => canView.value && can('transactions.view'))
const project = useRecord<ProjectWithMilestones | null>(async () => (canView.value ? (await api.get<ApiData<ProjectWithMilestones>>(`/projects/${id}`)).data : null))
const earned = useRecord<Profitability | null>(async () => (seesMoney.value ? (await api.get<ApiData<Profitability>>(`/projects/${id}/profitability`)).data : null))
const shown = computed(() => project.data.value)
useHead({ title: () => shown.value?.name ?? t('projects.title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

async function refresh(): Promise<void> {
  await Promise.all([project.refresh(), earned.refresh()])
}
async function retry(): Promise<void> {
  await Promise.all([project.load(), earned.load()])
  await giveFocusBack()
}

/** What stays of what came in, said so that it is no riddle when it is less than nothing. */
const aboutEarned = computed(() => {
  const now = earned.data.value
  if (!now) return ''
  if (!now.income.amount && !now.expenses.amount) return t('projects.earned.nothing')
  const { minutes, effective_hourly_rate: rate } = now
  const worked = minutes?.worked ?? 0
  if (rate && rate.amount > 0 && worked) {
    const amount = money(wholeUnits(rate))
    // Of little time the minutes are said too: 10,000 for 6 h 30 min is not 1,538 for each of 7 hours.
    if (worked < 600 && worked % 60) return t(now.expenses.amount ? 'projects.earned.each_time_after' : 'projects.earned.each_time', { amount, time: duration(worked) })
    return counted(now.expenses.amount ? 'projects.earned.each_hour_after' : 'projects.earned.each_hour', Math.round(worked / 60), { amount })
  }
  return now.expenses.amount ? t('projects.earned.after') : ''
})
const remaining = computed(() => (shown.value ? stillToCome(shown.value) : null))
const tiles = computed(() => 2 + Number(!!earned.data.value) + Number(!!remaining.value))
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="canView" :to="localePath('/app/projects')" :label="t('projects.title')" />
    <template v-if="!canView">
      <UiPageHeader :title="t('projects.title')" />
      <SettingsNoAccess />
    </template>
    <UiSkeleton v-else-if="project.pending.value" shape="card" />
    <ContactRecordError v-else-if="!shown" :error="project.error.value" :gone="t('projects.gone')" @retry="retry" />
    <div v-else class="flex flex-col gap-[22px]" data-testid="project">
      <UiPageHeader :title="shown.name" class="mb-0!">
        <template #actions>
          <UiButton v-if="can('invoicing.create')" icon="file-plus" :to="localePath(`/app/invoices/new?project=${id}`)" data-testid="project-invoice">{{ t('projects.actions.invoice') }}</UiButton>
          <UiButton v-if="can('time_tracking.create')" variant="secondary" icon="clock" :to="localePath(`/app/time?project=${id}`)" data-testid="project-add-time">{{ t('projects.actions.add_time') }}</UiButton>
          <UiButton v-if="shown.can.update || shown.can.delete" variant="secondary" icon="pencil" :to="localePath(`/app/projects/${id}/edit`)" data-testid="project-edit">{{ t('common.edit') }}</UiButton>
        </template>
      </UiPageHeader>
      <p class="-mt-4 text-body break-words text-muted" data-testid="project-about">
        <NuxtLink v-if="can('contacts.view')" :to="localePath(`/app/contacts/${shown.contact.id}`)" class="touch-area text-primary hover:underline"><bdi>{{ shown.contact.name }}</bdi></NuxtLink>
        <bdi v-else>{{ shown.contact.name }}</bdi>
        · {{ t(`projects.billing.${shown.billing_type}`) }} <template v-if="shown.hourly_rate && shown.billing_type === 'hourly'">· {{ money(shown.hourly_rate) }}</template>
        <template v-if="shown.status !== 'active'"> · <UiStatus>{{ t(`projects.statuses.${shown.status}`) }}</UiStatus></template>
      </p>

      <ProjectModulesNotice @answered="giveFocusBack" />
      <UiNotice v-if="project.stale.value || earned.stale.value" kind="attention" data-testid="stale">
        {{ t('contacts.stale') }}
        <template #action><UiButton variant="secondary" size="sm" @click="refresh">{{ t('states.retry') }}</UiButton></template>
      </UiNotice>

      <section v-if="seesMoney" aria-live="polite">
        <UiSkeleton v-if="earned.pending.value" shape="text" />
        <UiErrorState v-else-if="earned.error.value" :error="earned.error.value" @retry="earned.load()" />
        <template v-else-if="earned.data.value">
          <h2 class="text-body text-muted">{{ t(earned.data.value.profit.amount < 0 ? 'projects.earned.lost' : 'projects.earned.title') }}</h2>
          <AccountFigure v-bind="earned.data.value.profit" data-testid="earned" />
          <p v-if="aboutEarned" class="text-body text-muted" data-testid="earned-about">{{ aboutEarned }}</p>
          <DueConversionNote :conversion="earned.data.value" class="mt-1" />
        </template>
      </section>

      <div class="grid grid-cols-2 gap-[14px]" :class="{ 'lg:grid-cols-4': tiles === 4, 'lg:grid-cols-3': tiles === 3 }" data-testid="project-tiles">
        <UiStatTile :label="t('projects.received')"><UiMoney v-bind="shown.amounts.paid" plus /></UiStatTile>
        <UiStatTile v-if="earned.data.value" :label="t('projects.spent.title')"><UiMoney v-bind="earned.data.value.expenses" /><span v-if="shown.budget" class="block text-caption font-normal text-muted">{{ t('projects.spent.budget', { amount: money(shown.budget) }) }}</span></UiStatTile>
        <UiStatTile :label="t('projects.waiting')">
          <UiMoney v-bind="shown.amounts.open" />
          <span v-if="shown.amounts.overdue.amount" class="block text-caption font-semibold text-attention">{{ t('projects.late_of', { amount: money(shown.amounts.overdue) }) }}</span>
        </UiStatTile>
        <UiStatTile v-if="remaining" :label="t('projects.to_come')"><UiMoney v-bind="remaining" /></UiStatTile>
      </div>

      <div class="grid items-start gap-[22px] lg:grid-cols-[minmax(0,6fr)_minmax(0,5fr)]">
        <ProjectStages :project="shown" :refresh="refresh" />
        <div v-if="can('time_tracking.view') || seesMoney || shown.notes" class="flex flex-col gap-[22px]">
          <ProjectTime v-if="can('time_tracking.view')" :project-id="id" />
          <ProjectSpending v-if="seesMoney" :project-id="id" />
          <UiCard v-if="shown.notes" :title="t('projects.form.notes')" data-testid="project-notes"><p class="text-body break-words whitespace-pre-line text-ink" dir="auto">{{ shown.notes }}</p></UiCard>
        </div>
      </div>
    </div>
  </div>
</template>
