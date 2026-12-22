<script setup lang="ts">
// What a settings page shows to a member whose role does not include it, instead of calling an API that would
// answer 403.
const { t } = useI18n()
</script>

<template>
  <UiNotice kind="attention" data-testid="no-access">{{ t('settings.no_access') }}</UiNotice>
</template>
