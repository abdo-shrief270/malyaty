<script setup lang="ts">
import type { AdminDevice, AdminUserDetail } from '#layers/admin/app/types/admin'
import type { FeedbackSummary, UserClaude } from '#layers/admin/app/types/overview'
import type { UserActivity } from '#layers/analytics/app/types/analytics'
import type { ApiData } from '~/types/api'

// One user (GET /admin/users/{id}): who they are, how they sign in, their workspaces and devices, and what support
// can do. `can` in the answer says which of the changes are possible now. When they were here and how much they asked
// Claude and wrote to us come from other parts of the API, each for itself.
const { t } = useI18n()
const route = useRoute()
const localePath = useLocalePath()
const session = useSession()
const access = useAdminAccess()
const api = useAdminApi()
const labels = useAdminLabels()
const toasts = useToasts()

const path = `/users/${encodeURIComponent(String(route.params.id))}`
const detail = useRecord(async () => (await api.get<ApiData<AdminUserDetail>>(path)).data)
const user = computed(() => detail.data.value)
const name = computed(() => isolate(user.value?.name))
const shortName = computed(() => isolate(firstName(user.value?.name ?? '')))
const { has, linkTo } = useAdminSections()
const activity = useLoad(async () => (await api.get<ApiData<UserActivity>>(`${path}/activity`)).data, { immediate: has('growth') })
const claude = useLoad(async () => (await api.get<ApiData<UserClaude>>(`${path}/ai`)).data, { immediate: has('ai') })
const messages = useLoad(async () => (await api.get<ApiData<FeedbackSummary>>('/feedback/summary', { query: { filter: { user_id: String(route.params.id) } } })).data, { immediate: has('feedback') })
const messageCount = computed(() => Object.values(messages.data.value?.counts ?? {}).reduce((sum, count) => sum + count, 0))
// An empty list has nothing to show.
const messagesLink = computed(() => (messageCount.value && linkTo('feedback') ? localePath({ path: '/admin/feedback', query: { user_id: String(route.params.id) } }) : undefined))
const lastHere = computed(() => {
  const { last_seen_at: at, last_seen_on: on } = activity.data.value ?? {}
  return at ? labels.recent(at) : on ? labels.recentDay(on) : t('admin.not_yet')
})
const isMe = computed(() => user.value?.id === session.user.value?.id)

useHead({ title: () => user.value?.name ?? t('admin.nav.users') })

// --- changes ------------------------------------------------------------------------------------------------------
type Dialog = 'suspend' | 'restore' | 'sign_out' | 'impersonate' | 'device'
const action = useAdminChange(detail.refresh)
const dialog = ref<Dialog | null>(null)
const device = ref<AdminDevice | null>(null)
const dialogOpen = (which: Dialog) => computed({ get: () => dialog.value === which, set: (open) => (dialog.value = open ? which : null) })
const suspendOpen = dialogOpen('suspend')
const restoreOpen = dialogOpen('restore')
const signOutOpen = dialogOpen('sign_out')
const impersonateOpen = dialogOpen('impersonate')
const deviceOpen = dialogOpen('device')

function ask(which: Dialog, item: AdminDevice | null = null): void {
  action.clear()
  // Kept while the dialog closes, so its text does not change under the eyes of the reader.
  if (item) device.value = item
  dialog.value = which
}

// The admin did it to their own account: this session may be over, and nothing of the panel may stay on the screen.
async function leaveIfSignedOut(): Promise<boolean> {
  if (!isMe.value) return false
  if (await session.load(true)) return false
  hardNavigate(localePath('/auth/sign-in'))
  return true
}

function done(message: string, next?: AdminUserDetail): void {
  dialog.value = null
  toasts.success(message)
  if (next) detail.set(next)
}

async function suspend(reason: string): Promise<void> {
  const { ok, value } = await action.run(() => api.post<ApiData<AdminUserDetail>>(`${path}/suspend`, { reason }), t('admin.users.suspend.title', { name: name.value }))
  if (ok) done(t('admin.users.suspend.done', { name: name.value }), value.data)
}

async function restore(): Promise<void> {
  const { ok, value } = await action.run(() => api.post<ApiData<AdminUserDetail>>(`${path}/restore`), t('admin.users.restore.title', { name: name.value }))
  if (ok) done(t('admin.users.restore.done', { name: name.value }), value.data)
}

async function signOutEverywhere(): Promise<void> {
  const { ok, value } = await action.run(() => api.post<ApiData<AdminUserDetail> & { meta: { devices: number } }>(`${path}/sign-out`), t('admin.users.sign_out.title', { name: name.value }))
  if (!ok || (await leaveIfSignedOut())) return
  done(t('admin.users.sign_out.done', { name: name.value, count: labels.count(value.meta.devices) }), value.data)
}

async function revoke(): Promise<void> {
  const target = device.value
  if (!target) return
  const { ok } = await action.run(() => api.delete(`${path}/devices/${target.id}`), t('admin.users.revoke_about', { device: isolate(target.name), name: name.value }))
  if (!ok || (await leaveIfSignedOut())) return
  if (user.value) detail.set({ ...user.value, devices: user.value.devices.filter((item) => item.id !== target.id) })
  done(t('devices.revoked'))
}

const impersonation = useStartImpersonation()
function askImpersonate(): void {
  impersonation.action.clear()
  dialog.value = 'impersonate'
}
async function impersonate(reason: string): Promise<void> {
  if (user.value) await impersonation.start(user.value.id, reason, t('admin.impersonate.title', { name: name.value }))
}

const workspaceColumns = computed(() => [
  { key: 'name', label: t('admin.workspaces.columns.name') },
  { key: 'role', label: t('members.columns.role') },
  { key: 'status', label: t('members.columns.status') },
  { key: 'joined', label: t('admin.users.columns.joined_at') },
])
</script>

<template>
  <div>
    <AdminBackLink :to="localePath('/admin/users')" :label="t('admin.nav.users')" />
    <UiAsync :pending="detail.pending.value" skeleton="card">
      <AdminMissing v-if="detail.error.value || !user" :error="detail.error.value" :message="t('admin.users.missing')" :to="localePath('/admin/users')" :label="t('admin.nav.users')" @retry="detail.load()" />
      <div v-else class="flex flex-col gap-[22px]">
        <UiPageHeader :title="user.name" class="!mb-0">
          <template #actions>
            <UiButton variant="secondary" icon="mail" :to="`mailto:${user.email}`" data-testid="write">{{ t('admin.users.write', { name: shortName }) }}</UiButton>
            <UiButton v-if="user.can.impersonate" icon="circle-user" data-testid="impersonate" @click="askImpersonate">{{ t('admin.impersonate.action', { name: shortName }) }}</UiButton>
          </template>
        </UiPageHeader>

        <UiNotice v-if="detail.stale.value" kind="attention" data-testid="stale">
          {{ t('admin.stale') }}
          <template #action><UiButton variant="secondary" size="sm" @click="detail.refresh()">{{ t('states.retry') }}</UiButton></template>
        </UiNotice>
        <UiNotice v-if="user.suspended" kind="attention" :title="t(user.purge_after ? 'admin.users.deleted_title' : 'admin.users.suspended_title')" data-testid="suspended-notice">
          {{ user.purge_after ? t('admin.users.deleted_text', { when: labels.when(user.suspended_at), until: labels.when(user.purge_after) }) : t('admin.users.suspended_text', { when: labels.when(user.suspended_at) }) }}
        </UiNotice>

        <section :aria-label="t('admin.overview.figures')" class="grid grid-cols-2 gap-3.5 lg:grid-flow-col lg:auto-cols-fr lg:grid-cols-none" data-testid="figures">
          <AdminTile v-if="has('growth')" :label="t('admin.users.last_here')" :pending="activity.pending.value" :error="activity.error.value" :value="lastHere" @retry="activity.reload()" />
          <AdminTile :label="t('admin.users.columns.created')" :value="labels.day(user.created_at)" />
          <AdminTile
            v-if="has('ai')"
            :label="t('admin.overview.claude')"
            :pending="claude.pending.value"
            :error="claude.error.value"
            :value="labels.plural('admin.users.requests', claude.data.value?.calls ?? 0)"
            :note="claude.data.value?.calls ? labels.dollars(claude.data.value.cost_micros) : undefined"
            @retry="claude.reload()"
          />
          <AdminTile v-if="has('feedback')" :label="t('admin.users.messages')" :pending="messages.pending.value" :error="messages.error.value" :value="labels.count(messageCount)" :to="messagesLink" data-testid="messages-tile" @retry="messages.reload()" />
        </section>

        <div class="grid items-start gap-[22px] xl:grid-cols-[3fr_2fr]">
          <div class="flex min-w-0 flex-col gap-[22px]">
            <template v-if="activity.data.value && !activity.pending.value">
              <UserDaysCard :days="activity.data.value.days" />
              <UserStepsCard :steps="activity.data.value.steps" />
            </template>
            <UiSkeleton v-else-if="activity.pending.value" shape="card" />

          <UiCard :title="t('admin.nav.workspaces')">
            <UiEmptyState v-if="!user.workspaces.length" :message="t('admin.users.no_workspaces')" />
            <UiTable v-else :columns="workspaceColumns" :rows="user.workspaces" :row-key="(workspace) => workspace.id" :caption="t('admin.nav.workspaces')" data-testid="user-workspaces">
              <template #cell-name="{ row }">
                <span class="inline-flex flex-col max-md:items-end max-md:text-end">
                  <NuxtLink :to="localePath(`/admin/workspaces/${row.id}`)" class="font-semibold text-primary hover:text-primary-strong hover:underline"><bdi>{{ row.name }}</bdi></NuxtLink>
                  <span class="text-caption text-muted">{{ t(`workspaces.types.${row.type}`) }}</span>
                </span>
              </template>
              <template #cell-role="{ row }"><bdi>{{ row.role.name }}</bdi></template>
              <template #cell-status="{ row }">
                <UiStatus v-if="row.closed" kind="danger">{{ t('admin.workspaces.status.closed') }}</UiStatus>
                <UiStatus v-else :kind="row.status === 'active' ? 'positive' : 'attention'">{{ t(`members.status.${row.status}`) }}</UiStatus>
              </template>
              <template #cell-joined="{ row }"><span class="text-muted">{{ row.joined_at ? labels.day(row.joined_at) : t('admin.not_yet') }}</span></template>
            </UiTable>
          </UiCard>

          <UiCard :title="t('settings.sections.devices')" :description="t('admin.users.devices_text')">
            <UiEmptyState v-if="!user.devices.length" :message="t('devices.empty')" />
            <UiList v-else data-testid="user-devices">
              <UiListRow v-for="item in user.devices" :key="item.id" :data-device-id="item.id">
                <template #start>
                  <span class="inline-flex size-10 items-center justify-center rounded-nav bg-primary-soft text-primary-strong"><UiIcon name="devices" :size="22" /></span>
                </template>
                <template #title><bdi>{{ item.name }}</bdi></template>
                <template #caption>{{ t(`devices.platforms.${item.platform}`) }} · {{ t('devices.last_seen', { when: labels.when(item.last_seen_at) }) }}</template>
                <template #end><UiButton variant="secondary" size="sm" :data-testid="`revoke-${item.id}`" @click="ask('device', item)">{{ t('devices.revoke') }}<span class="sr-only"> {{ item.name }}</span></UiButton></template>
              </UiListRow>
            </UiList>
          </UiCard>
          </div>
          <div class="flex min-w-0 flex-col gap-[22px]">
            <UiCard :title="t('admin.users.profile')">
              <dl class="grid gap-4 sm:grid-cols-2 xl:grid-cols-1 2xl:grid-cols-2" data-testid="facts">
                <AdminFact :label="t('auth.fields.email')">
                  <span class="ltr-run break-all">{{ user.email }}</span><br>
                  <UiStatus v-if="user.email_verified" kind="positive">{{ user.email_verified_at ? t('admin.users.verified_on', { date: labels.day(user.email_verified_at) }) : t('profile.email_verified') }}</UiStatus>
                  <UiStatus v-else kind="attention">{{ t('profile.email_unverified') }}</UiStatus>
                </AdminFact>
                <AdminFact :label="t('security.two_factor.title')">
                  <UiStatus :kind="user.two_factor_enabled ? 'positive' : 'attention'">{{ user.two_factor_enabled ? t('security.two_factor.on') : t('security.two_factor.off') }}</UiStatus>
                </AdminFact>
                <AdminFact :label="t('admin.users.columns.status')"><AdminUserStatus :user="user" /></AdminFact>
                <AdminFact :label="t('profile.phone')"><span v-if="user.phone" class="ltr-run">{{ user.phone }}</span><template v-else>{{ t('admin.not_given') }}</template></AdminFact>
                <AdminFact :label="t('profile.language')">{{ labels.language(user.locale) }}</AdminFact>
                <AdminFact :label="t('profile.display_currency')">{{ labels.currency(user.display_currency) }} <span class="ltr-run text-muted">{{ user.display_currency }}</span></AdminFact>
                <AdminFact :label="t('workspaces.fields.timezone')"><span class="ltr-run">{{ user.timezone }}</span></AdminFact>
                <AdminFact :label="t('admin.users.columns.created')">{{ labels.when(user.created_at) }}</AdminFact>
                <AdminFact :label="t('admin.id')"><span class="ltr-run break-all">{{ user.id }}</span></AdminFact>
              </dl>
            </UiCard>

            <AdminSupportNote :user="user" :refresh="detail.refresh" @changed="detail.set" />

            <UiCard :title="t('admin.users.access')">
              <ul class="divide-y divide-line">
                <li class="flex flex-col items-start gap-2 pb-4">
                  <p class="text-body text-muted">{{ isMe ? t('admin.users.sign_out.text_self') : t('admin.users.sign_out.text') }}</p>
                  <UiButton variant="secondary" size="sm" :disabled="user.suspended" data-testid="sign-out-everywhere" @click="ask('sign_out')">{{ t('admin.users.sign_out.action') }}</UiButton>
                </li>
                <li class="flex flex-col items-start gap-2 pt-4">
                  <template v-if="user.can.restore">
                    <p class="text-body text-muted">{{ t('admin.users.restore.text') }}</p>
                    <UiButton variant="secondary" size="sm" data-testid="restore" @click="ask('restore')">{{ t('admin.users.restore.action') }}</UiButton>
                  </template>
                  <template v-else-if="user.can.suspend">
                    <p class="text-body text-muted">{{ t('admin.users.suspend.text') }}</p>
                    <UiButton variant="danger" size="sm" data-testid="suspend" @click="ask('suspend')">{{ t('admin.users.suspend.action') }}</UiButton>
                  </template>
                  <p v-else-if="user.super_admin" class="text-body text-muted" data-testid="super-admin-note">{{ t('admin.users.super_admin_note') }}</p>
                </li>
              </ul>
              <UiButton variant="link" class="-ms-1 mt-3" :to="localePath({ path: '/admin/audit-log', query: { subject_type: 'user', subject_id: user.id } })">{{ t('admin.audit.of_subject') }}</UiButton>
            </UiCard>
          </div>
        </div>

        <AdminReasonDialog v-model:open="suspendOpen" :title="t('admin.users.suspend.title', { name })" :message="t('admin.users.suspend.confirm')" :confirm-label="t('admin.users.suspend.action')" danger :pending="action.pending.value" :error="action.error.value" :reason-error="action.fieldError('reason')" data-testid="suspend-dialog" @confirm="suspend" />
        <UiConfirmDialog v-model:open="restoreOpen" :title="t('admin.users.restore.title', { name })" :message="t('admin.users.restore.confirm')" :confirm-label="t('admin.users.restore.action')" :pending="action.pending.value" :error="action.error.value" @confirm="restore" />
        <UiConfirmDialog v-model:open="signOutOpen" :title="t('admin.users.sign_out.title', { name })" :message="isMe ? t('admin.users.sign_out.confirm_self') : t('admin.users.sign_out.confirm')" :confirm-label="t('admin.users.sign_out.action')" danger :pending="action.pending.value" :error="action.error.value" @confirm="signOutEverywhere" />
        <UiConfirmDialog v-model:open="deviceOpen" :title="t('devices.revoke_title')" :message="t(isMe ? 'admin.users.revoke_text_self' : 'admin.users.revoke_text', { device: isolate(device?.name), name })" :confirm-label="t('devices.revoke')" danger :pending="action.pending.value" :error="action.error.value" @confirm="revoke" />
        <AdminReasonDialog
          v-model:open="impersonateOpen"
          :title="t('admin.impersonate.title', { name })"
          :message="t('admin.impersonate.text', { minutes: access.session.value?.impersonation.minutes ?? 0 })"
          :confirm-label="t('admin.impersonate.confirm')"
          :min="access.session.value?.impersonation.reason_min_length"
          :max="access.session.value?.impersonation.reason_max_length"
          :pending="impersonation.pending.value"
          :error="impersonation.action.error.value"
          :reason-error="impersonation.action.fieldError('reason')"
          data-testid="impersonate-dialog"
          @confirm="impersonate"
        >
          <p class="text-body text-muted">{{ t('admin.impersonate.recorded') }}</p>
        </AdminReasonDialog>
      </div>
    </UiAsync>
  </div>
</template>
