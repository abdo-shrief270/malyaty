<script setup lang="ts">
// A new custom role. Needs `tenancy.manage`.
const { t } = useI18n()
const { can } = useCapabilities()

useHead({ title: () => t('roles.create') })
</script>

<template>
  <SettingsNoAccess v-if="!can('tenancy.manage')" />
  <UiCard v-else :title="t('roles.create')">
    <SettingsRoleEditor />
  </UiCard>
</template>
