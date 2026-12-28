<script setup lang="ts">
// What a new account switched on for the workspace (docs/04 section 5), with a way back for who may switch modules. It
// stays until somebody answers it, on every page of the accounts.
const { t } = useI18n()
const { can } = useCapabilities()
const labels = useLabels()
const toasts = useToasts()
const accounts = useAccounts()
const form = useFormSubmit()

const names = computed(() => labels.list(accounts.switchedOn.value.map(labels.moduleName)))

function leave(): void {
  void keepFocusOn('[data-testid="add-account"]', '[data-testid="back"]', '[data-nav-key="accounts"]')
}

function dismiss(): void {
  accounts.switchedOn.value = []
  leave()
}

async function undo(): Promise<void> {
  const here = accounts.here()
  const name = names.value
  const { ok } = await form.run(accounts.undoSwitchOn)
  if (!ok || !here()) return
  toasts.success(t('features.switched_off', { name }))
  leave()
}
</script>

<template>
  <UiNotice v-if="accounts.switchedOn.value.length" :title="t('accounts.modules.title')" class="mb-[22px]" data-testid="modules-notice">
    <p>{{ t('accounts.modules.text', { modules: names }) }}</p>
    <p v-if="can('entitlements.manage')" class="text-caption text-muted">{{ t('accounts.modules.undo_hint') }}</p>
    <p v-if="form.error.value" role="alert" class="text-caption font-semibold text-danger" data-testid="modules-error">{{ form.error.value }}</p>
    <template #action>
      <UiButton v-if="can('entitlements.manage')" variant="secondary" size="sm" :loading="form.pending.value" data-testid="modules-undo" @click="undo">{{ t('accounts.modules.undo') }}</UiButton>
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="modules-dismiss" @click="dismiss">{{ t('common.dismiss') }}</UiButton>
    </template>
  </UiNotice>
</template>
