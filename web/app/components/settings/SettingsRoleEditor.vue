<script setup lang="ts">
import type { ApiData, Permission, Role } from '~/types/api'

// Create or edit a custom role (POST /roles, PATCH /roles/{id}) from the permission keys of GET /permissions,
// grouped by what they are about: `contacts.view` and `dues.view` belong to one module and are two things to decide. A
// system role is shown read-only. Two kinds of keys cannot be ticked: the owner-only ones
// (a custom role never has them) and the ones the caller does not hold (nobody hands out more than they hold;
// the API would answer `403 cannot_grant_more`).
const props = defineProps<{ role?: Role | null }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can, capabilities } = useCapabilities()
const labels = useLabels()
const toasts = useToasts()
const form = useFormSubmit()

const permissions = useLoad(async () => (await api.get<ApiData<Permission[]>>('/permissions')).data)

const name = ref(props.role?.name ?? '')
const selected = ref<Set<string>>(new Set(props.role?.permissions ?? []))

// The role the caller holds cannot be changed by them (`422 cannot_change_self`).
const own = computed(() => !!props.role && props.role.key === capabilities.value?.role)
const readOnly = computed(() => !can('tenancy.manage') || !!props.role?.is_system || own.value)

const groups = computed(() => {
  const byArea = new Map<string, Permission[]>()
  for (const permission of permissions.data.value ?? []) {
    const area = permission.key.slice(0, permission.key.lastIndexOf('.'))
    byArea.set(area, [...(byArea.get(area) ?? []), permission])
  }
  return [...byArea.entries()].map(([area, items]) => ({ area, name: labels.moduleName(area), items }))
})

function locked(permission: Permission): string | null {
  if (permission.owner_only) return t('roles.editor.owner_only')
  if (!can(permission.key)) return t('roles.editor.not_yours')
  return null
}

function toggle(key: string, on: boolean): void {
  const next = new Set(selected.value)
  if (on) next.add(key)
  else next.delete(key)
  selected.value = next
}

async function save(): Promise<void> {
  const body = { name: name.value.trim(), permissions: [...selected.value].sort() }
  const { ok } = await form.run(() => (props.role ? api.patch<ApiData<Role>>(`/roles/${props.role.id}`, body) : api.post<ApiData<Role>>('/roles', body)))
  if (!ok) return
  toasts.success(props.role ? t('common.saved') : t('roles.created'))
  await navigateTo(localePath('/app/settings/roles'))
}
</script>

<template>
  <form class="flex flex-col gap-5" novalidate data-testid="role-form" @submit.prevent="save">
    <UiNotice v-if="role?.is_system" kind="info" data-testid="role-system">{{ t('roles.editor.system') }}</UiNotice>
    <UiNotice v-else-if="own" kind="info">{{ t('roles.editor.own') }}</UiNotice>
    <UiNotice v-if="form.error.value" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>

    <div class="max-w-xl">
      <UiInput v-model="name" :label="t('roles.editor.name')" name="name" :maxlength="100" required :readonly="readOnly" :error="form.fieldError('name')" />
    </div>

    <div>
      <h3 class="text-section text-ink">{{ t('roles.editor.permissions') }}</h3>
      <p class="text-caption text-muted">{{ t('roles.editor.permissions_text') }}</p>
      <p v-if="form.fieldError('permissions')" class="text-caption font-semibold text-danger" role="alert">{{ form.fieldError('permissions') }}</p>
    </div>

    <UiAsync :pending="permissions.pending.value" :error="permissions.error.value" :empty="!groups.length" :empty-message="t('roles.editor.no_permissions')" @retry="permissions.reload()">
      <div class="grid gap-4 md:grid-cols-2">
        <fieldset v-for="group in groups" :key="group.area" class="rounded-tile bg-ground p-4" :data-permission-area="group.area">
          <legend class="float-start mb-1 w-full text-body font-bold text-ink">{{ group.name }}</legend>
          <div class="clear-both">
            <UiCheckbox
              v-for="permission in group.items"
              :key="permission.key"
              :model-value="selected.has(permission.key)"
              :label="labels.actionName(permission.action)"
              :hint="readOnly ? undefined : (locked(permission) ?? undefined)"
              :disabled="readOnly || !!locked(permission)"
              :name="permission.key"
              @update:model-value="(on: boolean) => toggle(permission.key, on)"
            />
          </div>
        </fieldset>
      </div>
    </UiAsync>

    <div class="flex flex-wrap gap-3">
      <UiButton v-if="!readOnly" type="submit" :loading="form.pending.value" data-testid="submit">{{ role ? t('common.save') : t('roles.create') }}</UiButton>
      <UiButton variant="secondary" :to="localePath('/app/settings/roles')">{{ readOnly ? t('common.back') : t('common.cancel') }}</UiButton>
    </div>
  </form>
</template>
