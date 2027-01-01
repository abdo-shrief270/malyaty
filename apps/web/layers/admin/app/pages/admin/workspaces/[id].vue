<script setup lang="ts">
import { Gift } from '@lucide/vue'
import type { AdminPlan, AdminUsage, AdminWorkspaceDetail, AdminWorkspaceMember } from '#layers/admin/app/types/admin'
import type { WorkspaceActivity } from '#layers/analytics/app/types/analytics'
import type { ApiData } from '~/types/api'

// One workspace (GET /admin/workspaces/{id}): its owner and members, its plan with the usage against the limits,
// what it was given on top of it, its modules, and closing or opening it.
const { t } = useI18n()
const route = useRoute()
const localePath = useLocalePath()
const api = useAdminApi()
const labels = useAdminLabels()
const toasts = useToasts()

const path = `/workspaces/${encodeURIComponent(String(route.params.id))}`
const detail = useRecord(async () => (await api.get<ApiData<AdminWorkspaceDetail>>(path)).data)
const workspace = computed(() => detail.data.value)
// When it was used is counted by another part of the API, so the page is there without it too.
const { has } = useAdminSections()
const activity = useLoad(async () => (await api.get<ApiData<WorkspaceActivity>>(`${path}/activity`)).data, { immediate: has('growth') })
const lastUsed = computed(() => (activity.data.value && !activity.pending.value ? Object.fromEntries(activity.data.value.modules.map((module) => [module.key, module.last_used_on])) : null))
const name = computed(() => isolate(workspace.value?.name))

useHead({ title: () => workspace.value?.name ?? t('admin.nav.workspaces') })

const action = useAdminChange(detail.refresh)

// --- the plan -----------------------------------------------------------------------------------------------------
const plans = useLoad(async () => (await api.get<ApiData<AdminPlan[]>>('/plans')).data)
const chosen = ref('')
const planEditing = ref(false)
const planOpen = ref(false)
const others = computed(() => (plans.data.value ?? []).filter((plan) => plan.id !== workspace.value?.plan.id))
const planOptions = computed(() => others.value.map((plan) => ({ value: plan.id, label: plan.name })))
const chosenPlan = computed(() => plans.data.value?.find((plan) => plan.id === chosen.value))

function askPlan(): void {
  if (!chosenPlan.value) return
  action.clear()
  planOpen.value = true
}

async function changePlan(): Promise<void> {
  const plan = chosenPlan.value
  if (!plan) return
  const { ok, value } = await action.run(() => api.put<ApiData<AdminWorkspaceDetail> & { meta: { changed: boolean } }>(`${path}/plan`, { plan_id: plan.id }), t('admin.workspaces.plan.title', { name: name.value }))
  if (!ok) return
  planOpen.value = false
  planEditing.value = false
  detail.set(value.data)
  chosen.value = ''
  toasts.success(t(value.meta.changed ? 'admin.workspaces.plan.done' : 'admin.workspaces.plan.same', { name: name.value, plan: isolate(plan.name) }))
}

// --- more than the plan -------------------------------------------------------------------------------------------------
const givable = computed(() => (workspace.value?.closed ? [] : (workspace.value?.usage ?? []).filter((row) => GIVABLE_METRICS.includes(row.metric) && row.plan_limit !== null)))
const giveOpen = ref(false)
const giveMetric = ref('')
const giveForm = useTemplateRef<{ turnTo: (metric: string) => Promise<void>; isSaving: boolean }>('giveForm')
function openGive(metric?: string): void {
  if (giveForm.value && metric) return void giveForm.value.turnTo(metric)
  giveMetric.value = metric ?? givable.value.find((row) => !row.allowance)?.metric ?? givable.value[0]?.metric ?? ''
  giveOpen.value = true
}
async function closeGive(): Promise<void> {
  giveOpen.value = false
  await keepFocus('[data-testid="give-more"]')
}

const takeOpen = ref(false)
const taking = ref<AdminUsage | null>(null)
function askTake(row: AdminUsage): void {
  action.clear()
  taking.value = row
  takeOpen.value = true
}
const takeValues = computed(() => {
  const metric = taking.value?.metric ?? ''
  return { metric: labels.metricName(metric), name: name.value, plan: isolate(labels.limitText(metric, taking.value?.plan_limit ?? 0)), used: isolate(labels.metricValue(metric, taking.value?.used ?? 0)) }
})
async function takeBack(): Promise<void> {
  const row = taking.value
  if (!row) return
  const values = takeValues.value
  const { ok, value } = await action.run(() => api.delete<ApiData<AdminWorkspaceDetail>>(`${path}/allowances/${encodeURIComponent(row.metric)}`), t('admin.workspaces.give.take_title', values))
  if (!ok) return
  takeOpen.value = false
  detail.set(value.data)
  toasts.success(t('admin.workspaces.give.taken', values))
  await keepFocus('[data-testid="give-more"]')
}

// --- closing and opening --------------------------------------------------------------------------------------------
const closeOpen = ref(false)
const restoreOpen = ref(false)

function askClose(): void {
  action.clear()
  closeOpen.value = true
}
function askRestore(): void {
  action.clear()
  restoreOpen.value = true
}

async function close(reason: string): Promise<void> {
  const { ok, value } = await action.run(() => api.post<ApiData<AdminWorkspaceDetail>>(`${path}/close`, { reason }), t('admin.workspaces.close.title', { name: name.value }))
  if (!ok) return
  closeOpen.value = false
  detail.set(value.data)
  toasts.success(t('admin.workspaces.close.done', { name: name.value }))
}

async function restore(): Promise<void> {
  const { ok, value } = await action.run(() => api.post<ApiData<AdminWorkspaceDetail>>(`${path}/restore`), t('admin.workspaces.restore.title', { name: name.value }))
  if (!ok) return
  restoreOpen.value = false
  detail.set(value.data)
  toasts.success(t('admin.workspaces.restore.done', { name: name.value }))
}

const memberColumns = computed(() => [
  { key: 'member', label: t('members.columns.member') },
  { key: 'role', label: t('members.columns.role') },
  { key: 'status', label: t('members.columns.status') },
  { key: 'joined', label: t('admin.users.columns.joined_at') },
])
const about = computed(() => {
  const now = workspace.value
  if (!now) return []
  return [
    { key: 'type', label: t('workspaces.fields.type'), text: t(`workspaces.types.${now.type}`) },
    { key: 'currency', label: t('workspaces.fields.base_currency'), text: `${labels.currency(now.base_currency)} ${isolate(now.base_currency)}` },
    { key: 'country', label: t('workspaces.fields.country'), text: labels.country(now.country) },
    { key: 'timezone', label: t('workspaces.fields.timezone'), text: now.timezone, ltr: true },
    { key: 'locale', label: t('workspaces.fields.locale'), text: labels.language(now.locale) },
    { key: 'budget_mode', label: t('admin.workspaces.budget_mode'), text: t(`admin.workspaces.budget_modes.${now.budget_mode}`) },
    { key: 'members', label: t('admin.workspaces.columns.members'), text: labels.count(now.members_count) },
    { key: 'created', label: t('admin.workspaces.columns.created'), text: labels.when(now.created_at) },
    { key: 'id', label: t('admin.id'), text: now.id, ltr: true },
  ]
})
const facts = 'flex items-start justify-between gap-4 py-2.5'
const memberKind = (member: AdminWorkspaceMember) => (member.status === 'active' ? 'positive' : 'attention')
</script>

<template>
  <div>
    <AdminBackLink :to="localePath('/admin/workspaces')" :label="t('admin.nav.workspaces')" />
    <UiAsync :pending="detail.pending.value" skeleton="card">
      <AdminMissing v-if="detail.error.value || !workspace" :error="detail.error.value" :message="t('admin.workspaces.missing')" :to="localePath('/admin/workspaces')" :label="t('admin.nav.workspaces')" @retry="detail.load()" />
      <div v-else class="flex flex-col gap-[22px]">
        <UiPageHeader :title="workspace.name" class="!mb-0">
          <template v-if="givable.length" #actions>
            <UiButton :aria-expanded="giveOpen" :disabled="giveOpen" data-testid="give-more" @click="openGive()"><UiIcon :icon="Gift" :size="17" />{{ t('admin.workspaces.give.open') }}</UiButton>
          </template>
        </UiPageHeader>

        <UiNotice v-if="detail.stale.value" kind="attention" data-testid="stale">
          {{ t('admin.stale') }}
          <template #action><UiButton variant="secondary" size="sm" @click="detail.refresh()">{{ t('states.retry') }}</UiButton></template>
        </UiNotice>
        <UiNotice v-if="workspace.closed" kind="attention" :title="t('admin.workspaces.closed_title')" data-testid="closed-notice">
          {{ workspace.purge_after ? t('admin.workspaces.closed_by_owner_text', { when: labels.when(workspace.closed_at), until: labels.when(workspace.purge_after) }) : t('admin.workspaces.closed_text', { when: labels.when(workspace.closed_at) }) }}
          <template #action><UiButton variant="secondary" size="sm" data-testid="restore" @click="askRestore">{{ t('admin.workspaces.restore.action') }}</UiButton></template>
        </UiNotice>

        <div class="grid items-start gap-[22px] xl:grid-cols-[3fr_2fr]">
          <div class="flex min-w-0 flex-col gap-[22px]">
            <UiCard :title="t('admin.workspaces.plan.name', { plan: isolate(workspace.plan.name) })">
              <template #action>
                <UiButton variant="secondary" size="sm" class="bg-ground!" :aria-expanded="planEditing" data-testid="change-plan-open" @click="planEditing = !planEditing">{{ t('admin.workspaces.plan.action') }}</UiButton>
              </template>
              <div v-if="planEditing" class="border-b border-line pb-4" data-testid="change-plan">
                <UiErrorState v-if="plans.error.value" :error="plans.error.value" @retry="plans.reload()" />
                <p v-else-if="!plans.pending.value && !others.length" class="text-body text-muted">{{ t('admin.workspaces.plan.only_one') }}</p>
                <form v-else class="flex flex-wrap items-end gap-3" @submit.prevent="askPlan">
                  <UiSelect v-model="chosen" class="min-w-0 flex-1 basis-48" :label="t('admin.workspaces.plan.change_to')" name="plan" :placeholder="t('admin.workspaces.plan.choose')" :options="planOptions" :disabled="plans.pending.value" />
                  <UiButton type="submit" variant="secondary" class="bg-ground!" :disabled="!chosenPlan" data-testid="change-plan-submit">{{ t('admin.workspaces.plan.action') }}</UiButton>
                </form>
              </div>
              <AdminUsageList :rows="workspace.usage" :editable="!workspace.closed" :busy="giveForm?.isSaving || action.pending.value" @change="openGive" @take="askTake" />
            </UiCard>

            <AdminGiveForm v-if="giveOpen && givable.length" ref="giveForm" v-model:metric="giveMetric" :workspace="workspace" :rows="givable" :refresh="detail.refresh" @given="detail.set" @close="closeGive" />

            <UiCard :title="t('settings.sections.members')">
              <UiEmptyState v-if="!workspace.members.length" :message="t('admin.workspaces.no_members')" />
              <UiTable v-else :columns="memberColumns" :rows="workspace.members" :row-key="(member) => member.id" :caption="t('settings.sections.members')" data-testid="workspace-members">
                <template #cell-member="{ row }">
                  <AdminPerson v-if="row.user" :user="row.user" class="max-md:items-end max-md:text-end" />
                  <span v-else class="ltr-run break-all">{{ row.invited_email }}</span>
                </template>
                <template #cell-role="{ row }"><bdi>{{ row.role.name }}</bdi></template>
                <template #cell-status="{ row }"><UiStatus :kind="memberKind(row)">{{ t(`members.status.${row.status}`) }}</UiStatus></template>
                <template #cell-joined="{ row }"><span class="text-muted">{{ row.joined_at ? labels.day(row.joined_at) : t('admin.not_yet') }}</span></template>
              </UiTable>
            </UiCard>

            <UiCard v-if="!workspace.closed" :title="t('admin.workspaces.close.section')">
              <div class="flex flex-col items-start gap-3">
                <p class="text-body text-muted">{{ t('admin.workspaces.close.text') }}</p>
                <UiButton variant="danger" size="sm" data-testid="close" @click="askClose">{{ t('admin.workspaces.close.action') }}</UiButton>
              </div>
            </UiCard>
          </div>

          <div class="flex min-w-0 flex-col gap-[22px]">
            <UiCard :title="t('admin.workspaces.about')">
              <dl class="divide-y divide-line text-body" data-testid="facts">
                <div :class="facts"><dt class="shrink-0 text-muted">{{ t('admin.workspaces.columns.owner') }}</dt><dd class="min-w-0 text-end"><AdminPerson :user="workspace.owner" class="items-end" /></dd></div>
                <div v-for="fact in about" :key="fact.key" :class="facts">
                  <dt class="shrink-0 text-muted">{{ fact.label }}</dt>
                  <dd class="min-w-0 text-end break-words text-ink"><bdi :class="fact.ltr ? 'ltr-run break-all' : ''">{{ fact.text }}</bdi></dd>
                </div>
                <div :class="facts"><dt class="shrink-0 text-muted">{{ t('members.columns.status') }}</dt><dd class="text-end"><UiStatus :kind="workspace.closed ? 'danger' : 'positive'">{{ workspace.closed ? t('admin.workspaces.status.closed') : t('admin.workspaces.status.open') }}</UiStatus></dd></div>
                <div v-if="has('growth')" :class="facts">
                  <dt class="shrink-0 text-muted">{{ t('admin.workspaces.last_used') }}</dt>
                  <dd class="min-w-0 text-end text-ink">
                    <span v-if="activity.pending.value" class="text-muted">{{ t('states.loading') }}</span>
                    <span v-else-if="activity.error.value" data-testid="activity-error">{{ t('states.error') }} <UiButton variant="link" @click="activity.reload()">{{ t('states.retry') }}</UiButton></span>
                    <span v-else data-testid="last-used-on">{{ activity.data.value?.last_used_on ? labels.recentDay(activity.data.value.last_used_on) : t('admin.not_yet') }}</span>
                  </dd>
                </div>
              </dl>
              <UiButton variant="link" class="-ms-1 mt-2" :to="localePath({ path: '/admin/audit-log', query: { subject_type: 'workspace', subject_id: workspace.id } })">{{ t('admin.audit.of_subject') }}</UiButton>
            </UiCard>

            <UiCard :title="t('admin.nav.modules')" :description="t('admin.workspaces.modules.text')">
              <AdminWorkspaceModules :workspace="workspace" :last-used="lastUsed" :refresh="detail.refresh" @changed="detail.set" />
            </UiCard>
          </div>
        </div>

        <UiConfirmDialog
          v-model:open="takeOpen"
          :title="t('admin.workspaces.give.take_title', takeValues)"
          :message="t(taking && taking.plan_limit !== null && taking.used >= taking.plan_limit ? 'admin.workspaces.give.take_over' : 'admin.workspaces.give.take_text', takeValues)"
          :confirm-label="t('admin.workspaces.give.take')"
          danger
          :pending="action.pending.value"
          :error="action.error.value"
          @confirm="takeBack"
        />
        <UiConfirmDialog
          v-model:open="planOpen"
          :title="t('admin.workspaces.plan.confirm_title', { name, plan: isolate(chosenPlan?.name) })"
          :message="t('admin.workspaces.plan.confirm_text')"
          :confirm-label="t('admin.workspaces.plan.action')"
          :pending="action.pending.value"
          :error="action.error.value"
          @confirm="changePlan"
        />
        <AdminReasonDialog
          v-model:open="closeOpen"
          :title="t('admin.workspaces.close.title', { name })"
          :message="t('admin.workspaces.close.confirm')"
          :confirm-label="t('admin.workspaces.close.action')"
          danger
          :pending="action.pending.value"
          :error="action.error.value"
          :reason-error="action.fieldError('reason')"
          @confirm="close"
        />
        <UiConfirmDialog
          v-model:open="restoreOpen"
          :title="t('admin.workspaces.restore.title', { name })"
          :message="t('admin.workspaces.restore.confirm')"
          :confirm-label="t('admin.workspaces.restore.action')"
          :pending="action.pending.value"
          :error="action.error.value"
          @confirm="restore"
        />
      </div>
    </UiAsync>
  </div>
</template>
