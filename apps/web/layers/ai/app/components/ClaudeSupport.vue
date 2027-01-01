<script setup lang="ts">
// In the place of anything that agrees or writes to Claude, while an admin acts as the user (useImpersonation()).
const { t } = useI18n()
</script>

<template>
  <UiNotice data-testid="claude-support">
    {{ t('claude.support') }}
    <template v-if="$slots.action" #action><slot name="action" /></template>
  </UiNotice>
</template>
