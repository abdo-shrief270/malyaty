<script setup lang="ts">
import type { ApiData, Role } from '~/types/api'

// One role (GET /roles/{id}): a custom role in the editor, a system role read-only.
const { t } = useI18n()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()

const canView = computed(() => can('tenancy.view'))
const role = useLoad(async () => (canView.value ? (await api.get<ApiData<Role>>(`/roles/${encodeURIComponent(String(route.params.id))}`)).data : null))

useHead({ title: () => role.data.value?.name ?? t('settings.sections.roles') })
</script>

<template>
  <SettingsNoAccess v-if="!canView" />
  <UiCard v-else :title="role.data.value?.name ?? t('settings.sections.roles')">
    <UiAsync :pending="role.pending.value" :error="role.error.value" skeleton="form" @retry="role.reload()">
      <SettingsRoleEditor v-if="role.data.value" :role="role.data.value" />
    </UiAsync>
  </UiCard>
</template>
