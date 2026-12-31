<script setup lang="ts">
import type { AdminPlan, AdminWorkspaceDetail, AdminWorkspaceMember } from '#layers/admin/app/types/admin'
import type { WorkspaceActivity } from '#layers/analytics/app/types/analytics'
import type { ApiData } from '~/types/api'

// One workspace (GET /admin/workspaces/{id}): its owner and members, its plan with the usage against the limits,
// its modules, and closing or opening it.
const { t } = useI18n()
const route = useRoute()
const localePath = useLocalePath()
const api = useAdminApi()
const labels = useAdminLabels()
const toasts = useToasts()

const path = computed(() => `/workspaces/${encodeURIComponent(String(route.params.id))}`)
const detail = useLoad(async () => (await api.get<ApiData<AdminWorkspaceDetail>>(path.value)).data, { watch: [path] })
const workspace = computed(() => detail.data.value)
// When it was used is counted by another part of the API, so the page is there without it too.
const { has } = useAdminSections()
const activity = useLoad(async () => (await api.get<ApiData<WorkspaceActivity>>(`${path.value}/activity`)).data, { watch: has('growth') ? [path] : [], immediate: has('growth') })
const lastUsed = computed(() => (activity.data.value && !activity.pending.value ? Object.fromEntries(activity.data.value.modules.map((module) => [module.key, module.last_used_on])) : null))
const name = computed(() => isolate(workspace.value?.name))

useHead({ title: () => workspace.value?.name ?? t('admin.nav.workspaces') })

const action = useAdminAction()

// --- the plan -----------------------------------------------------------------------------------------------------
const plans = useLoad(async () => (await api.get<ApiData<AdminPlan[]>>('/plans')).data)
const chosen = ref('')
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
  const { ok, value } = await action.run(() => api.put<ApiData<AdminWorkspaceDetail> & { meta: { changed: boolean } }>(`${path.value}/plan`, { plan_id: plan.id }), t('admin.workspaces.plan.title', { name: name.value }))
  if (!ok) return
  planOpen.value = false
  detail.data.value = value.data
  chosen.value = ''
  toasts.success(t(value.meta.changed ? 'admin.workspaces.plan.done' : 'admin.workspaces.plan.same', { name: name.value, plan: isolate(plan.name) }))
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
  const { ok, value } = await action.run(() => api.post<ApiData<AdminWorkspaceDetail>>(`${path.value}/close`, { reason }), t('admin.workspaces.close.title', { name: name.value }))
  if (!ok) return
  closeOpen.value = false
  detail.data.value = value.data
  toasts.success(t('admin.workspaces.close.done', { name: name.value }))
}

async function restore(): Promise<void> {
  const { ok, value } = await action.run(() => api.post<ApiData<AdminWorkspaceDetail>>(`${path.value}/restore`), t('admin.workspaces.restore.title', { name: name.value }))
  if (!ok) return
  restoreOpen.value = false
  detail.data.value = value.data
  toasts.success(t('admin.workspaces.restore.done', { name: name.value }))
}

const memberColumns = computed(() => [
  { key: 'member', label: t('members.columns.member') },
  { key: 'role', label: t('members.columns.role') },
  { key: 'status', label: t('members.columns.status') },
  { key: 'joined', label: t('admin.users.columns.joined_at') },
])
const memberKind = (member: AdminWorkspaceMember) => (member.status === 'active' ? 'positive' : 'attention')
</script>

<template>
  <div>
    <AdminBackLink :to="localePath('/admin/workspaces')" :label="t('admin.nav.workspaces')" />
    <UiAsync :pending="detail.pending.value" skeleton="card">
      <AdminMissing v-if="detail.error.value || !workspace" :error="detail.error.value" :message="t('admin.workspaces.missing')" :to="localePath('/admin/workspaces')" :label="t('admin.nav.workspaces')" @retry="detail.reload()" />
      <div v-else class="flex flex-col gap-[22px]">
        <UiPageHeader :title="workspace.name" class="!mb-0" />

        <UiNotice v-if="workspace.closed" kind="attention" :title="t('admin.workspaces.closed_title')" data-testid="closed-notice">
          {{ workspace.purge_after ? t('admin.workspaces.closed_by_owner_text', { when: labels.when(workspace.closed_at), until: labels.when(workspace.purge_after) }) : t('admin.workspaces.closed_text', { when: labels.when(workspace.closed_at) }) }}
          <template #action><UiButton variant="secondary" size="sm" data-testid="restore" @click="askRestore">{{ t('admin.workspaces.restore.action') }}</UiButton></template>
        </UiNotice>

        <div class="grid items-start gap-[22px] xl:grid-cols-2">
          <UiCard :title="t('admin.workspaces.about')">
            <dl class="grid gap-4 sm:grid-cols-2" data-testid="facts">
              <AdminFact :label="t('admin.workspaces.columns.owner')"><AdminPerson :user="workspace.owner" /></AdminFact>
              <AdminFact :label="t('workspaces.fields.type')">{{ t(`workspaces.types.${workspace.type}`) }}</AdminFact>
              <AdminFact :label="t('members.columns.status')"><UiStatus :kind="workspace.closed ? 'danger' : 'positive'">{{ workspace.closed ? t('admin.workspaces.status.closed') : t('admin.workspaces.status.open') }}</UiStatus></AdminFact>
              <AdminFact :label="t('admin.workspaces.columns.members')">{{ labels.count(workspace.members_count) }}</AdminFact>
              <AdminFact :label="t('workspaces.fields.base_currency')">{{ labels.currency(workspace.base_currency) }} <span class="ltr-run text-muted">{{ workspace.base_currency }}</span></AdminFact>
              <AdminFact :label="t('workspaces.fields.country')">{{ labels.country(workspace.country) }}</AdminFact>
              <AdminFact :label="t('workspaces.fields.timezone')"><span class="ltr-run">{{ workspace.timezone }}</span></AdminFact>
              <AdminFact :label="t('workspaces.fields.locale')">{{ labels.language(workspace.locale) }}</AdminFact>
              <AdminFact :label="t('admin.workspaces.budget_mode')">{{ t(`admin.workspaces.budget_modes.${workspace.budget_mode}`) }}</AdminFact>
              <AdminFact :label="t('admin.workspaces.columns.created')">{{ labels.when(workspace.created_at) }}</AdminFact>
              <AdminFact v-if="has('growth')" :label="t('admin.workspaces.last_used')">
                <span v-if="activity.pending.value" class="text-muted">{{ t('states.loading') }}</span>
                <span v-else-if="activity.error.value" data-testid="activity-error">{{ t('states.error') }} <UiButton variant="link" class="-ms-1" @click="activity.reload()">{{ t('states.retry') }}</UiButton></span>
                <span v-else class="inline-block first-letter:uppercase" data-testid="last-used-on">{{ activity.data.value?.last_used_on ? labels.recentDay(activity.data.value.last_used_on) : t('admin.not_yet') }}</span>
              </AdminFact>
              <AdminFact :label="t('admin.id')"><span class="ltr-run break-all">{{ workspace.id }}</span></AdminFact>
            </dl>
            <UiButton variant="link" class="-ms-1 mt-3" :to="localePath({ path: '/admin/audit-log', query: { subject_type: 'workspace', subject_id: workspace.id } })">{{ t('admin.audit.of_subject') }}</UiButton>
          </UiCard>

          <UiCard :title="t('admin.workspaces.plan.title')" :description="t('admin.workspaces.plan.current', { plan: isolate(workspace.plan.name) })">
            <AdminUsageList :rows="workspace.usage" />
            <div class="border-t border-line pt-4" data-testid="change-plan">
              <UiErrorState v-if="plans.error.value" :error="plans.error.value" @retry="plans.reload()" />
              <p v-else-if="!plans.pending.value && !others.length" class="text-body text-muted">{{ t('admin.workspaces.plan.only_one') }}</p>
              <form v-else class="flex flex-wrap items-end gap-3" @submit.prevent="askPlan">
                <UiSelect v-model="chosen" class="min-w-0 flex-1 basis-48" :label="t('admin.workspaces.plan.change_to')" name="plan" :placeholder="t('admin.workspaces.plan.choose')" :options="planOptions" :disabled="plans.pending.value" />
                <UiButton type="submit" variant="secondary" :disabled="!chosenPlan" data-testid="change-plan-submit">{{ t('admin.workspaces.plan.action') }}</UiButton>
              </form>
            </div>
          </UiCard>
        </div>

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

        <UiCard :title="t('admin.nav.modules')" :description="t('admin.workspaces.modules.text')">
          <AdminWorkspaceModules :workspace="workspace" :last-used="lastUsed" @changed="(next: AdminWorkspaceDetail) => (detail.data.value = next)" />
        </UiCard>

        <UiCard v-if="!workspace.closed" :title="t('admin.workspaces.close.section')">
          <div class="flex flex-col items-start gap-3">
            <p class="text-body text-muted">{{ t('admin.workspaces.close.text') }}</p>
            <UiButton variant="danger" size="sm" data-testid="close" @click="askClose">{{ t('admin.workspaces.close.action') }}</UiButton>
          </div>
        </UiCard>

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
