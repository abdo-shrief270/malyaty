<script setup lang="ts">
// Asks for the second factor when a change needs one (useSecondFactor()). The layout renders it once, so it opens
// over whatever dialog the change was made in. A wrong code stays here with the reason; closing it gives up on the
// change.
const { t } = useI18n()
const api = useApi()
const describe = useAdminErrorMessage()
const secondFactor = useSecondFactor()

const code = ref('')
const withRecovery = ref(false)
const pending = ref(false)
const error = ref<string | null>(null)
const field = ref<HTMLElement | null>(null)

watch(secondFactor.open, (open) => {
  if (open) {
    code.value = ''
    withRecovery.value = false
    error.value = null
  } else {
    // Escape, the scrim or Cancel. After a right code the question is answered already and this does nothing.
    secondFactor.settle(false)
  }
})
onBeforeUnmount(() => secondFactor.settle(false))

function toggle(): void {
  withRecovery.value = !withRecovery.value
  code.value = ''
  error.value = null
}

async function prove(): Promise<void> {
  const value = code.value.trim()
  if (!value || pending.value) return
  pending.value = true
  error.value = null
  try {
    // Without `challenge`: proves the factor again for the session that is signed in (contracts/openapi/auth.yaml).
    await api.post('/auth/2fa/challenge', withRecovery.value ? { recovery_code: value } : { code: value })
    secondFactor.settle(true)
  } catch (cause) {
    error.value = describe(cause)
    code.value = ''
    field.value?.querySelector('input')?.focus()
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <UiDialog v-model:open="secondFactor.open.value" :title="t('admin.second_factor.title')" :description="withRecovery ? t('auth.two_factor.recovery_text') : t('admin.second_factor.text')" data-testid="second-factor">
    <form class="flex flex-col gap-4" novalidate data-testid="second-factor-form" @submit.prevent="prove">
      <UiNotice v-if="error" kind="danger" data-testid="second-factor-error">{{ error }}</UiNotice>
      <div ref="field">
        <UiInput
          :key="withRecovery ? 'recovery' : 'app'"
          v-model="code"
          :label="withRecovery ? t('auth.two_factor.recovery_code') : t('auth.two_factor.code')"
          :name="withRecovery ? 'recovery_code' : 'code'"
          :autocomplete="withRecovery ? 'off' : 'one-time-code'"
          :inputmode="withRecovery ? 'text' : 'numeric'"
          :maxlength="withRecovery ? undefined : 6"
          dir="ltr"
          required
        />
      </div>
      <div>
        <UiButton variant="link" data-testid="second-factor-toggle" @click="toggle">{{ withRecovery ? t('auth.two_factor.use_code') : t('auth.two_factor.use_recovery') }}</UiButton>
      </div>
      <div class="flex flex-wrap justify-end gap-3">
        <UiButton variant="secondary" size="sm" data-testid="second-factor-cancel" @click="secondFactor.open.value = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" size="sm" :loading="pending" :disabled="!code.trim()" data-testid="second-factor-submit">{{ t('auth.two_factor.submit') }}</UiButton>
      </div>
    </form>
  </UiDialog>
</template>
