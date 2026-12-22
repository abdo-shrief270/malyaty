<script setup lang="ts">
import type { ApiData, ApiPage, Member, MemberStatus, Role } from '~/types/api'

// Members and open invitations of the workspace (contracts/openapi/tenancy.yaml): list, invite, change a role,
// suspend and restore, remove, withdraw an invitation, leave. The controls show for members who hold
// `tenancy.manage`; handing the workspace over (giving the owner role) for the one who holds `tenancy.delete`.
// Nobody hands out more than they hold: the API's `403 cannot_grant_more` is explained with the missing permissions.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const workspaces = useWorkspaces()
const { can, refresh: refreshCapabilities } = useCapabilities()
const toasts = useToasts()
const describe = useApiErrorMessage()

useHead({ title: () => t('settings.sections.members') })

const canView = computed(() => can('tenancy.view'))
const canManage = computed(() => can('tenancy.manage'))
const canHandOver = computed(() => can('tenancy.delete'))

const status = ref<'' | MemberStatus>('')
const members = useCursorList<Member>(
  (cursor) =>
    canView.value
      ? api.get<ApiPage<Member>>('/members', { query: { cursor, limit: 25, filter: { status: status.value } } })
      : Promise.resolve({ data: [], meta: { next_cursor: null } }),
  { watch: [status] },
)
const roles = useLoad(async () => (canView.value ? (await api.get<ApiData<Role[]>>('/roles')).data : []))

const statusChoices = computed(() => (['active', 'invited', 'suspended'] as const).map((value) => ({ value, label: t(`members.status.${value}`) })))
// The owner role is never given with an invitation, and through a role change only by the owner (a hand-over).
const invitableRoles = computed(() => (roles.data.value ?? []).filter((role) => role.key !== 'owner').map((role) => ({ value: role.id, label: role.name })))
const ownerRoleId = computed(() => (roles.data.value ?? []).find((role) => role.key === 'owner')?.id ?? null)

function roleChoices(member: Member) {
  return (roles.data.value ?? [])
    .filter((role) => role.key !== 'owner' || (canHandOver.value && member.status === 'active'))
    .map((role) => ({ value: role.id, label: role.key === 'owner' ? t('members.hand_over.choice', { role: role.name }) : role.name }))
}

const columns = computed(() => [
  { key: 'member', label: t('members.columns.member') },
  { key: 'role', label: t('members.columns.role') },
  { key: 'status', label: t('members.columns.status') },
  { key: 'actions', label: t('members.columns.actions'), align: 'end' as const, hideLabel: true },
])

const isOwner = (member: Member): boolean => member.role.key === 'owner'
// What the caller may do to a row. The API has the last word (`cannot_grant_more`, `owner_is_fixed`...).
const editable = (member: Member): boolean => canManage.value && !member.is_me && !isOwner(member)
const statusKind = (member: Member) => (member.status === 'active' ? 'positive' : member.status === 'invited' ? 'attention' : 'neutral')

// A refusal for one row is shown in that row.
const rowErrors = ref<Record<string, string>>({})
const busy = ref<string | null>(null)
// A role select shows what was picked even when the change did not happen (refused, or the hand-over was
// cancelled). Bumping this remounts the selects so they show the member's real role again.
const selectVersion = ref(0)

async function act(member: Member, action: () => Promise<unknown>, done: string): Promise<boolean> {
  busy.value = member.id
  const { [member.id]: _cleared, ...rest } = rowErrors.value
  rowErrors.value = rest
  try {
    await action()
    toasts.success(done)
    return true
  } catch (error) {
    rowErrors.value = { ...rowErrors.value, [member.id]: describe(error) }
    selectVersion.value += 1
    return false
  } finally {
    busy.value = null
  }
}

function replace(updated: Member): void {
  members.items.value = members.items.value.map((item) => (item.id === updated.id ? updated : item))
}

// --- role change and hand-over ----------------------------------------------------------------------------------
const handOver = ref<Member | null>(null)
const handOverOpen = ref(false)
const handOverForm = useFormSubmit()
watch(handOverOpen, (open) => {
  if (!open) selectVersion.value += 1
})

async function changeRole(member: Member, roleId: string): Promise<void> {
  if (!roleId || roleId === member.role.id) return
  if (roleId === ownerRoleId.value) {
    handOver.value = member
    handOverForm.clear()
    handOverOpen.value = true
    return
  }
  await act(member, async () => replace((await api.patch<ApiData<Member>>(`/members/${member.id}`, { role_id: roleId })).data), t('members.role_changed'))
}

async function confirmHandOver(): Promise<void> {
  const member = handOver.value
  if (!member || !ownerRoleId.value) return
  const { ok } = await handOverForm.run(() => api.patch<ApiData<Member>>(`/members/${member.id}`, { role_id: ownerRoleId.value }))
  if (!ok) return
  handOverOpen.value = false
  toasts.success(t('members.hand_over.done', { name: member.user?.name ?? '' }))
  // The caller is an admin now: everything built from their rights is stale.
  await Promise.all([workspaces.load(true), refreshCapabilities({ fresh: true }), members.reload()])
}

async function setStatus(member: Member, next: 'active' | 'suspended'): Promise<void> {
  await act(
    member,
    async () => replace((await api.patch<ApiData<Member>>(`/members/${member.id}`, { status: next })).data),
    next === 'suspended' ? t('members.suspended') : t('members.restored'),
  )
}

// --- remove, withdraw, leave ------------------------------------------------------------------------------------
const removal = ref<Member | null>(null)
const removeOpen = ref(false)
const removeForm = useFormSubmit()

const removalKind = computed(() => (removal.value?.is_me ? 'leave' : removal.value?.status === 'invited' ? 'withdraw' : 'remove'))
const removalName = computed(() => removal.value?.user?.name ?? removal.value?.invited_email ?? '')

function askRemove(member: Member): void {
  removal.value = member
  removeForm.clear()
  removeOpen.value = true
}

async function confirmRemove(): Promise<void> {
  const member = removal.value
  if (!member) return
  const kind = removalKind.value
  const { ok } = await removeForm.run(() => api.delete(`/members/${member.id}`))
  if (!ok) return
  removeOpen.value = false
  toasts.success(t(`members.${kind}.done`))
  if (kind === 'leave') {
    const left = workspaces.currentId.value
    if (left) await workspaces.remove(left)
    await navigateTo(localePath(workspaces.current.value ? '/app' : '/app/workspaces/new'))
    return
  }
  members.items.value = members.items.value.filter((item) => item.id !== member.id)
}

// --- invite -----------------------------------------------------------------------------------------------------
const inviteOpen = ref(false)
const inviteForm = useFormSubmit()
const inviteEmail = ref('')
const inviteRole = ref('')

function openInvite(): void {
  inviteEmail.value = ''
  inviteRole.value = (roles.data.value ?? []).find((role) => role.key === 'member')?.id ?? ''
  inviteForm.clear()
  inviteOpen.value = true
}

async function invite(): Promise<void> {
  const { ok } = await inviteForm.run(() => api.post<ApiData<Member>>('/members/invite', { email: inviteEmail.value.trim(), role_id: inviteRole.value }))
  if (!ok) return
  inviteOpen.value = false
  toasts.success(t('members.invite.sent', { email: inviteEmail.value.trim() }))
  await members.reload()
}
</script>

<template>
  <SettingsNoAccess v-if="!canView" />
  <UiCard v-else :title="t('settings.sections.members')" :description="t('members.text')">
    <template v-if="canManage" #action>
      <UiButton size="sm" icon="user-plus" data-testid="invite-member" @click="openInvite">{{ t('members.invite.action') }}</UiButton>
    </template>

    <div class="mb-3 max-w-xs">
      <UiSelect v-model="status" :label="t('members.filter')" :options="statusChoices" :placeholder="t('members.status.all')" name="status" />
    </div>

    <UiAsync :pending="members.pending.value" :error="members.error.value" :empty="!members.items.value.length" :empty-message="t('members.empty')" @retry="members.reload()">
      <UiTable :columns="columns" :rows="members.items.value" :row-key="(member) => member.id" :caption="t('settings.sections.members')" data-testid="members">
        <template #cell-member="{ row }">
          <span class="block font-semibold" :data-member-id="row.id">
            {{ row.user?.name ?? row.invited_email }}
            <UiStatus v-if="row.is_me" class="ms-1">{{ t('members.you') }}</UiStatus>
          </span>
          <span v-if="row.user" class="block text-caption text-muted"><span class="ltr-run">{{ row.user.email }}</span></span>
          <span v-else-if="row.invite_expires_at" class="block text-caption text-muted">{{ t('members.invite.expires', { when: formatDate(row.invite_expires_at, locale) }) }}</span>
          <span v-if="rowErrors[row.id]" role="alert" class="block text-caption font-semibold text-danger" :data-testid="`member-error-${row.id}`">{{ rowErrors[row.id] }}</span>
        </template>
        <template #cell-role="{ row }">
          <UiSelect
            v-if="editable(row) && row.status !== 'invited' && roles.data.value?.length"
            :key="`${row.id}:${row.role.id}:${selectVersion}`"
            :model-value="row.role.id"
            :label="t('members.role_of', { name: row.user?.name ?? '' })"
            hide-label
            :options="roleChoices(row)"
            :disabled="busy === row.id"
            :data-testid="`member-role-${row.id}`"
            @update:model-value="(value: string) => changeRole(row, value)"
          />
          <span v-else>{{ row.role.name }}</span>
        </template>
        <template #cell-status="{ row }">
          <UiStatus :kind="statusKind(row)">{{ t(`members.status.${row.status}`) }}</UiStatus>
        </template>
        <template #cell-actions="{ row }">
          <span class="flex flex-wrap justify-end gap-2">
            <template v-if="editable(row)">
              <UiButton v-if="row.status === 'active'" variant="secondary" size="sm" :disabled="busy === row.id" :data-testid="`member-suspend-${row.id}`" @click="setStatus(row, 'suspended')">{{ t('members.suspend') }}</UiButton>
              <UiButton v-else-if="row.status === 'suspended'" variant="secondary" size="sm" :disabled="busy === row.id" :data-testid="`member-restore-${row.id}`" @click="setStatus(row, 'active')">{{ t('members.restore') }}</UiButton>
              <UiButton variant="secondary" size="sm" :disabled="busy === row.id" :data-testid="`member-remove-${row.id}`" @click="askRemove(row)">
                {{ row.status === 'invited' ? t('members.withdraw.action') : t('members.remove.action') }}
              </UiButton>
            </template>
            <UiButton v-else-if="row.is_me && !isOwner(row)" variant="secondary" size="sm" data-testid="member-leave" @click="askRemove(row)">{{ t('members.leave.action') }}</UiButton>
          </span>
        </template>
      </UiTable>
      <UiLoadMore :has-more="members.hasMore.value" :loading="members.loadingMore.value" :error="members.moreError.value" @more="members.loadMore()" />
    </UiAsync>

    <UiDialog v-model:open="inviteOpen" :title="t('members.invite.title')" :description="t('members.invite.text')">
      <form id="invite-form" class="flex flex-col gap-4" novalidate data-testid="invite-form" @submit.prevent="invite">
        <UiNotice v-if="inviteForm.error.value" kind="danger" data-testid="invite-error">{{ inviteForm.error.value }}</UiNotice>
        <UiInput v-model="inviteEmail" :label="t('auth.fields.email')" type="email" name="email" inputmode="email" dir="ltr" autocomplete="off" required :error="inviteForm.fieldError('email')" />
        <UiSelect v-model="inviteRole" :label="t('members.columns.role')" :options="invitableRoles" :placeholder="t('members.invite.choose_role')" name="role_id" required :error="inviteForm.fieldError('role_id')" />
      </form>
      <template #actions>
        <UiButton variant="secondary" size="sm" @click="inviteOpen = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" form="invite-form" size="sm" :loading="inviteForm.pending.value" data-testid="invite-submit">{{ t('members.invite.submit') }}</UiButton>
      </template>
    </UiDialog>

    <UiConfirmDialog
      v-model:open="removeOpen"
      :title="t(`members.${removalKind}.title`, { name: removalName })"
      :message="t(`members.${removalKind}.text`)"
      :confirm-label="t(`members.${removalKind}.action`)"
      danger
      :pending="removeForm.pending.value"
      :error="removeForm.error.value"
      @confirm="confirmRemove"
    />

    <UiConfirmDialog
      v-model:open="handOverOpen"
      :title="t('members.hand_over.title', { name: handOver?.user?.name ?? '' })"
      :message="t('members.hand_over.text')"
      :confirm-label="t('members.hand_over.action')"
      danger
      :pending="handOverForm.pending.value"
      :error="handOverForm.error.value"
      @confirm="confirmHandOver"
    />
  </UiCard>
</template>
