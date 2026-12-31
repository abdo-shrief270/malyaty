<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Project } from '#layers/projects/app/types/projects'
import type { TimeEntry, TimeFilter, TimeTotals } from '../../../types/time'

// Hours worked (packages/contracts/openapi/time_tracking.yaml): a week at a time, day by day. With a project in the address
// it is all the time on that one.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { user } = useSession()
const { today } = useExchangeRates()
const toasts = useToasts()
const stillHere = useStillHere()
const { duration, day: dayText, invoiceName, money } = useWorkText()
const { totalsOf } = useTimeTotals()

useHead({ title: () => t('time.title') })

const canView = computed(() => can('time_tracking.view'))
const canInvoice = computed(() => can('invoicing.create'))
const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const { filters } = useQueryFilters(['project', 'week'] as const)
const projectId = computed(() => (/^[0-9a-z]{26}$/i.test(filters.project) ? filters.project : undefined))

// --- the project of the address --------------------------------------------------------------------------------------------
const project = shallowRef<Project | null>(null)
watch(
  projectId,
  async (id) => {
    if (project.value?.id !== id) project.value = null
    if (!id || !can('projects.view')) return
    try {
      const { data } = await api.get<ApiData<Project>>(`/projects/${id}`)
      if (projectId.value === id && stillHere()) project.value = data
    } catch (cause) {
      // It is gone: all the time is still there.
      if (isGone(cause) && projectId.value === id && stillHere()) filters.project = ''
    }
  },
  { immediate: true },
)

// --- a week ----------------------------------------------------------------------------------------------------------------
const thisWeek = computed(() => weekStart(today.value))
const week = computed(() => (isDueDay(filters.week) && filters.week < thisWeek.value ? weekStart(filters.week) : thisWeek.value))
const isThisWeek = computed(() => week.value === thisWeek.value)
const weekTitle = computed(() => (projectId.value ? t('time.all') : isThisWeek.value ? t('time.this_week') : t('time.week_of', { from: formatDate(week.value, locale.value), to: formatDate(addDays(week.value, 6), locale.value) })))
function goTo(start: string): void {
  filters.week = start >= thisWeek.value ? '' : start
}

const list = canView.value ? useTimeList((): TimeFilter => (projectId.value ? { project_id: projectId.value } : { worked_on: { from: week.value, to: addDays(week.value, 6) } })) : null
const days = computed(() => (list ? timeDays(list.items.value, list.hasMore.value) : []))
function dayName(day: string): string {
  const near = dayText(day)
  if (day === today.value || day === addDays(today.value, -1)) return near.charAt(0).toLocaleUpperCase(locale.value) + near.slice(1)
  return t('time.day', { weekday: new Intl.DateTimeFormat(intlLocale(locale.value), { weekday: 'long', timeZone: 'UTC' }).format(new Date(`${day}T00:00:00Z`)), date: near })
}

// --- the totals -------------------------------------------------------------------------------------------------------------
const totals = useRecord<{ week: TimeTotals; month: TimeTotals; open: TimeTotals } | null>(async () => {
  if (!canView.value) return null
  const own = projectId.value ? { project_id: projectId.value } : {}
  const [week_, month, open] = await Promise.all([
    totalsOf({ ...own, worked_on: { from: thisWeek.value, to: today.value } }),
    totalsOf({ ...own, worked_on: { from: monthStart(today.value), to: today.value } }),
    totalsOf({ ...own, billable: 'true', invoiced: 'false' }),
  ])
  return { week: week_, month, open }
})
watch([projectId, today], () => void totals.load())
const openMinutes = computed(() => totals.data.value?.open.not_invoiced_minutes ?? 0)

async function refresh(): Promise<void> {
  await Promise.all([list?.reloadQuietly(), totals.refresh()])
}
async function retry(): Promise<void> {
  await Promise.all([list?.reload(), totals.load()])
  await giveFocusBack()
}

// --- one entry changes --------------------------------------------------------------------------------------------------------
const chosen = shallowRef<TimeEntry | null>(null)
const formOpen = ref(false)
const askOpen = ref(false)
const removing = useFormSubmit()
let giveBack: () => Promise<void> = giveFocusBack
function change(entry: TimeEntry): void {
  chosen.value = entry
  giveBack = rowPlace('data-time-id', entry.id, '[data-testid="time-list"] button')
  formOpen.value = true
}
function ask(): void {
  formOpen.value = false
  removing.clear()
  askOpen.value = true
}
watch([formOpen, askOpen], ([form, question]) => {
  if (!form && !question) void giveBack()
})
async function onSaved(): Promise<void> {
  toasts.success(t('common.saved'))
  await refresh()
  await giveBack()
}
async function onBehind(message: string): Promise<void> {
  toasts.error(message)
  await refresh()
  await giveBack()
}
async function remove(): Promise<void> {
  const entry = chosen.value
  if (!entry) return
  const { ok } = await removing.run(async () => {
    try {
      await api.delete(`/time-entries/${entry.id}`)
    } catch (cause) {
      // Somebody else deleted it: that is what was wanted.
      if (isGone(cause)) return
      if (isBehind(cause) && stillHere()) {
        await refresh()
        if (isAnswerLost(cause) && !list?.error.value && !list?.items.value.some((item) => item.id === entry.id)) return
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  askOpen.value = false
  toasts.success(t('time.removed'))
  await refresh()
  await giveBack()
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="canView && project" :to="localePath(`/app/projects/${project.id}`)" :label="project.name" />
    <UiPageHeader :title="project ? t('time.title_of', { project: isolate(project.name) }) : t('time.title')">
      <template v-if="projectId && canView" #actions>
        <UiButton variant="secondary" :to="localePath('/app/time')" data-testid="time-all-projects">{{ t('time.all_projects') }}</UiButton>
      </template>
    </UiPageHeader>
    <SettingsNoAccess v-if="!canView || !list" />
    <div v-else class="flex flex-col gap-[18px] lg:gap-[22px]">
      <TimeAdd v-if="can('time_tracking.create')" :project="project" @added="refresh" />

      <UiSkeleton v-if="totals.pending.value" shape="tiles" />
      <div v-else-if="totals.data.value" class="grid grid-cols-2 gap-[14px]" :class="can('invoicing.view') ? 'lg:grid-cols-3' : ''" data-testid="time-totals">
        <UiStatTile :label="t('time.this_week')">{{ duration(totals.data.value.week.minutes) }}</UiStatTile>
        <UiStatTile v-if="can('invoicing.view')" :label="t('time.not_invoiced')">
          {{ duration(openMinutes) }}
          <span v-if="totals.data.value.open.not_invoiced_worth?.amount" class="block text-caption font-normal text-muted" data-testid="open-worth">{{ t('time.worth', { amount: money(totals.data.value.open.not_invoiced_worth) }) }}</span>
        </UiStatTile>
        <UiStatTile :label="t('time.this_month')" class="max-lg:last:odd:col-span-2">{{ duration(totals.data.value.month.minutes) }}</UiStatTile>
      </div>
      <DueConversionNote v-if="totals.data.value && can('invoicing.view')" :conversion="totals.data.value.open" />

      <UiCard :title="weekTitle" data-testid="time-list">
        <template #action>
          <div class="flex flex-wrap items-center justify-end gap-2">
            <TimeInvoiceButton v-if="canInvoice && openMinutes" :minutes="openMinutes" :project-id="projectId" />
            <template v-if="!projectId">
              <UiIconButton icon="chevron-left" class="rtl:-scale-x-100" :label="t('time.week_before')" data-testid="week-before" @click="goTo(addDays(week, -7))" />
              <UiIconButton v-if="!isThisWeek" icon="chevron-right" class="rtl:-scale-x-100" :label="t('time.week_after')" data-testid="week-after" @click="goTo(addDays(week, 7))" />
            </template>
          </div>
        </template>
        <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!days.length" :empty-message="t(projectId ? 'time.empty_project' : 'time.empty_week')" @retry="retry">
          <div class="flex flex-col divide-y divide-line">
            <section v-for="group in days" :key="group.day" class="py-3 first:pt-0" :data-day="group.day">
              <h3 class="flex flex-wrap justify-between gap-x-4 text-caption font-normal text-ink">
                <span>{{ dayName(group.day) }}</span>
                <span v-if="group.minutes !== null" class="text-muted">{{ duration(group.minutes) }}</span>
              </h3>
              <ul>
                <li v-for="entry in group.entries" :key="entry.id" class="flex min-h-14 items-center justify-between gap-4 py-1.5" :data-time-id="entry.id">
                  <div class="min-w-0">
                    <button v-if="entry.can.update || entry.can.delete" type="button" class="touch-area text-start text-row break-words text-ink hover:text-primary" data-testid="time-open" @click="change(entry)"><bdi>{{ entry.note || t('projects.time.no_note') }}</bdi></button>
                    <p v-else class="text-row break-words text-ink"><bdi>{{ entry.note || t('projects.time.no_note') }}</bdi></p>
                    <p class="text-caption break-words text-muted">
                      <NuxtLink v-if="can('projects.view')" :to="localePath(`/app/projects/${entry.project.id}`)" class="touch-area hover:text-primary"><bdi>{{ entry.project.name }}</bdi></NuxtLink>
                      <bdi v-else>{{ entry.project.name }}</bdi>
                      <template v-if="entry.user.id !== user?.id"> · <bdi>{{ entry.user.name }}</bdi></template>
                    </p>
                  </div>
                  <div class="flex shrink-0 flex-col items-end">
                    <span class="text-amount whitespace-nowrap text-ink">{{ duration(entry.minutes) }}</span>
                    <NuxtLink v-if="entry.invoice" :to="localePath(`/app/invoices/${entry.invoice.id}`)" class="touch-area text-caption text-primary hover:underline" data-testid="time-invoice">{{ invoiceName(entry.invoice) }}</NuxtLink>
                    <span v-else-if="entry.is_invoiced" class="text-caption text-muted">{{ t('time.invoiced') }}</span>
                    <span v-else-if="!entry.billable" class="text-caption text-muted">{{ t('work.not_paid_for') }}</span>
                  </div>
                </li>
              </ul>
            </section>
          </div>
          <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="list.loadMore()" />
        </UiAsync>
      </UiCard>
    </div>

    <TimeEntryDialog v-if="chosen" :key="chosen.id" v-model:open="formOpen" :entry="chosen" @saved="onSaved" @behind="onBehind" @remove="ask" />
    <UiConfirmDialog v-model:open="askOpen" :title="t('time.remove.title')" :message="chosen ? t('time.remove.text', { time: duration(chosen.minutes), project: isolate(chosen.project.name) }) : undefined" :confirm-label="t('common.delete')" danger :pending="removing.pending.value" :error="removing.error.value" @confirm="remove" />
  </div>
</template>
