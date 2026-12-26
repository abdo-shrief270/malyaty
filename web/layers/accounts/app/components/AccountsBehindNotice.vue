<script setup lang="ts">
// The accounts on screen could not be brought up to date (after a change, or when they were asked for again).
const { t } = useI18n()
const describe = useApiErrorMessage()
const accounts = useAccounts()
const trying = ref(false)

async function retry(): Promise<void> {
  trying.value = true
  await accounts.refresh()
  trying.value = false
  void keepFocusOn('[data-testid="add-account"]', '[data-testid="back"]', '[data-nav-key="accounts"]')
}
</script>

<template>
  <UiNotice v-if="accounts.isBehind.value" kind="attention" :title="t('shell.refresh_failed')" class="mb-[22px]" data-testid="accounts-behind">
    {{ describe(accounts.failure.value) }}
    <template #action>
      <UiButton variant="secondary" size="sm" :loading="trying" data-testid="accounts-behind-retry" @click="retry">{{ t('states.retry') }}</UiButton>
    </template>
  </UiNotice>
</template>
