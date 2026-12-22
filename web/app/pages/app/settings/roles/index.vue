<script setup lang="ts">
import type { ApiData, Role } from '~/types/api'

// The roles of the workspace (GET /roles): the four system roles, then the workspace's own. A custom role can be
// edited and, when nobody holds it, deleted (`409 role_in_use` otherwise). Rights always come from the permission
// keys a role holds, never from its name.
const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()

useHead({ title: () => t('settings.sections.roles') })

const canView = computed(() => can('tenancy.view'))
const canManage = computed(() => can('tenancy.manage'))
const roles = useLoad(async () => (canView.value ? (await api.get<ApiData<Role[]>>('/roles')).data : []))

const target = ref<Role | null>(null)
const open = ref(false)
const form = useFormSubmit()

function ask(role: Role): void {
  target.value = role
  form.clear()
  open.value = true
}

async function remove(): Promise<void> {
  const role = target.value
  if (!role) return
  const { ok } = await form.run(() => api.delete(`/roles/${role.id}`))
  if (!ok) return
  open.value = false
  toasts.success(t('roles.deleted'))
  await roles.reload()
}
</script>

<template>
  <SettingsNoAccess v-if="!canView" />
  <UiCard v-else :title="t('settings.sections.roles')" :description="t('roles.text')">
    <template v-if="canManage" #action>
      <UiButton size="sm" icon="plus" :to="localePath('/app/settings/roles/new')" data-testid="new-role">{{ t('roles.create') }}</UiButton>
    </template>

    <UiAsync :pending="roles.pending.value" :error="roles.error.value" :empty="!roles.data.value?.length" :empty-message="t('roles.empty')" @retry="roles.reload()">
      <UiList data-testid="roles">
        <UiListRow v-for="role in roles.data.value ?? []" :key="role.id" :title="role.name" :data-role-id="role.id">
          <template #caption>
            {{ role.is_system ? t('roles.system') : t('roles.custom') }} · {{ t('roles.permission_count', { count: role.permissions.length }) }}
          </template>
          <template #end>
            <UiButton variant="secondary" size="sm" :to="localePath(`/app/settings/roles/${role.id}`)" :data-testid="`role-open-${role.id}`">
              {{ canManage && !role.is_system ? t('common.edit') : t('common.view') }}
            </UiButton>
            <UiButton v-if="canManage && !role.is_system" variant="secondary" size="sm" :data-testid="`role-delete-${role.id}`" @click="ask(role)">{{ t('common.delete') }}</UiButton>
          </template>
        </UiListRow>
      </UiList>
    </UiAsync>

    <UiConfirmDialog
      v-model:open="open"
      :title="t('roles.delete_title', { name: target?.name ?? '' })"
      :message="t('roles.delete_text')"
      :confirm-label="t('common.delete')"
      danger
      :pending="form.pending.value"
      :error="form.error.value"
      @confirm="remove"
    />
  </UiCard>
</template>
