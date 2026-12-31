<script setup lang="ts">
import type { ApiData, Persona, Workspace } from '~/types/api'

// The current workspace (GET, PATCH and DELETE /workspaces/{id}). Rename, country, timezone and language need
// `tenancy.manage`; who it is for changes within the type; the type and the base currency never change. Closing the workspace needs `tenancy.delete`
// (the owner), the workspace's name typed out, and for a user with two-factor authentication a fresh code
// (`403 two_factor_required`, answered through POST /auth/2fa/challenge).
const { t, locale } = useI18n()
const api = useApi()
const workspaceApi = useWorkspaceApi()
const workspaces = useWorkspaces()
const { can, refresh: refreshCapabilities } = useCapabilities()
const toasts = useToasts()
const form = useFormSubmit()

useHead({ title: () => t('settings.sections.workspace') })

const persona = ref<Persona>('essentials')
const name = ref('')
const country = ref('')
const timezone = ref('')
const language = ref('')

const workspace = useLoad(async () => {
  const id = workspaces.currentId.value
  const { data } = await workspaceApi.get<ApiData<Workspace>>(`/workspaces/${id}`, { workspaceId: id })
  persona.value = data.persona
  name.value = data.name
  country.value = data.country
  timezone.value = data.timezone
  language.value = data.locale
  return data
})

// A company stays one: the type is fixed.
const personas = computed<Persona[]>(() => (workspace.data.value?.type === 'personal' ? ['essentials', 'freelancer'] : []))
const canManage = computed(() => can('tenancy.manage'))
const countries = computed(() => withCurrent(countryChoices(locale.value), country.value))
const timezones = computed(() => withCurrent(timezoneChoices(), timezone.value))
const languages = computed(() => [
  { value: 'ar', label: t('languages.ar') },
  { value: 'en', label: t('languages.en') },
])

async function save(): Promise<void> {
  const id = workspace.data.value?.id
  if (!id) return
  const before = workspace.data.value?.persona
  const { ok, value } = await form.run(() =>
    workspaceApi.patch<ApiData<Workspace>>(`/workspaces/${id}`, { ...(persona.value === before ? {} : { persona: persona.value }), name: name.value.trim(), country: country.value, timezone: timezone.value, locale: language.value }, { workspaceId: id }),
  )
  if (!ok) return
  workspace.data.value = value.data
  workspaces.upsert(value.data)
  // Navigation and quick actions follow who it is for.
  if (value.data.persona !== before) void refreshCapabilities({ fresh: true })
  toasts.success(t('common.saved'))
}

// --- closing the workspace --------------------------------------------------------------------------------------
const deleteOpen = ref(false)
const deleteForm = useFormSubmit()
const typedName = ref('')
const needsCode = ref(false)
const code = ref('')

function askDelete(): void {
  typedName.value = ''
  code.value = ''
  needsCode.value = false
  deleteForm.clear()
  deleteOpen.value = true
}

async function remove(): Promise<void> {
  const id = workspace.data.value?.id
  if (!id) return
  const { ok } = await deleteForm.run(async () => {
    // Prove the second factor first when the API asked for it; that opens sensitive actions for 15 minutes.
    if (needsCode.value) await api.post('/auth/2fa/challenge', twoFactorAnswer(code.value))
    await workspaceApi.delete(`/workspaces/${id}`, { workspaceId: id })
  })
  if (!ok) {
    if (deleteForm.errorCode.value === 'two_factor_required') {
      needsCode.value = true
      deleteForm.error.value = t('workspace.delete.needs_code')
    }
    return
  }
  deleteOpen.value = false
  toasts.success(t('workspace.delete.done'))
  await workspaces.remove(id)
}
</script>

<template>
  <SettingsNoAccess v-if="!can('tenancy.view')" />
  <div v-else class="flex flex-col gap-[22px]">
    <UiCard :title="t('settings.sections.workspace')" :description="canManage ? t('workspace.text') : t('workspace.read_only')">
      <UiAsync :pending="workspace.pending.value" :error="workspace.error.value" skeleton="form" :skeleton-count="4" @retry="workspace.reload()">
        <form v-if="workspace.data.value" class="flex max-w-xl flex-col gap-5" novalidate data-testid="workspace-settings-form" @submit.prevent="save">
          <UiNotice v-if="form.error.value" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>
          <UiInput v-model="name" :label="t('workspaces.fields.name')" name="name" :maxlength="100" required :readonly="!canManage" :error="form.fieldError('name')" />
          <PersonaChoice v-if="canManage && personas.length" v-model="persona" :personas="personas" :label="t('workspaces.fields.persona_of')" :hint="t('workspaces.fields.persona_hint')" :error="form.fieldError('persona')" />
          <dl class="grid grid-cols-2 gap-3">
            <div v-if="!canManage || !personas.length" class="rounded-tile bg-ground px-4 py-3">
              <dt class="text-caption text-muted">{{ t('workspaces.fields.type') }}</dt>
              <dd class="text-body font-semibold text-ink">{{ t(`workspaces.personas.${workspace.data.value.persona}`) }}</dd>
            </div>
            <div class="rounded-tile bg-ground px-4 py-3">
              <dt class="text-caption text-muted">{{ t('workspaces.fields.base_currency') }}</dt>
              <dd class="text-body font-semibold text-ink"><span class="ltr-run">{{ workspace.data.value.base_currency }}</span></dd>
            </div>
          </dl>
          <UiSelect v-model="country" :label="t('workspaces.fields.country')" :options="countries" name="country" :disabled="!canManage" :error="form.fieldError('country')" />
          <UiSelect v-model="timezone" :label="t('workspaces.fields.timezone')" :options="timezones" name="timezone" :disabled="!canManage" :hint="t('workspaces.fields.timezone_hint')" :error="form.fieldError('timezone')" />
          <UiSelect v-model="language" :label="t('workspaces.fields.locale')" :options="languages" name="locale" :disabled="!canManage" :hint="t('workspaces.fields.locale_hint')" :error="form.fieldError('locale')" />
          <div v-if="canManage">
            <UiButton type="submit" :loading="form.pending.value" data-testid="submit">{{ t('common.save') }}</UiButton>
          </div>
        </form>
      </UiAsync>
    </UiCard>

    <UiCard v-if="can('tenancy.delete') && workspace.data.value" :title="t('workspace.delete.title')" :description="t('workspace.delete.text')">
      <UiButton variant="danger" icon="trash" data-testid="delete-workspace" @click="askDelete">{{ t('workspace.delete.action') }}</UiButton>
    </UiCard>

    <UiConfirmDialog
      v-model:open="deleteOpen"
      :title="t('workspace.delete.confirm_title', { name: workspace.data.value?.name ?? '' })"
      :message="t('workspace.delete.confirm_text')"
      :confirm-label="t('workspace.delete.action')"
      danger
      :pending="deleteForm.pending.value"
      :error="deleteForm.error.value"
      :confirm-disabled="typedName.trim() !== workspace.data.value?.name || (needsCode && !code.trim())"
      @confirm="remove"
    >
      <UiInput v-model="typedName" :label="t('workspace.delete.type_name')" name="confirm_name" autocomplete="off" />
      <UiCodeInput v-if="needsCode" v-model="code" />
    </UiConfirmDialog>
  </div>
</template>
