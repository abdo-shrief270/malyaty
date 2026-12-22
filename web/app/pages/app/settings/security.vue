<script setup lang="ts">
import type { ApiData, TwoFactorSetup, User } from '~/types/api'

// Password and two-factor authentication (contracts/openapi/auth.yaml).
//   - a new password needs the current one and signs every other session and device out
//   - switching 2FA on: POST /auth/2fa/enable gives the secret (shown as a QR code and as text), a first code
//     confirms it (POST /auth/2fa/confirm) and the recovery codes are shown once
//   - switching it off needs a code or a recovery code (POST /auth/2fa/disable)
const { t } = useI18n()
const api = useApi()
const session = useSession()
const toasts = useToasts()

useHead({ title: () => t('settings.sections.security') })

// --- password ---------------------------------------------------------------------------------------------------
const passwordForm = useFormSubmit()
const currentPassword = ref('')
const newPassword = ref('')
const confirmation = ref('')
const mismatch = ref(false)

async function changePassword(): Promise<void> {
  mismatch.value = newPassword.value !== confirmation.value
  if (mismatch.value) return
  const { ok, value } = await passwordForm.run(() => api.patch<ApiData<User>>('/me', { password: newPassword.value, current_password: currentPassword.value }))
  if (!ok) return
  session.establish(value.data)
  currentPassword.value = newPassword.value = confirmation.value = ''
  toasts.success(t('security.password.changed'))
}

// --- two-factor -------------------------------------------------------------------------------------------------
const twoFactorForm = useFormSubmit()
const enabled = computed(() => session.user.value?.two_factor_enabled ?? false)
const setup = ref<TwoFactorSetup | null>(null)
const code = ref('')
// Shown once, right after confirming; never stored.
const recoveryCodes = ref<string[] | null>(null)

function setEnabled(value: boolean): void {
  if (session.user.value) session.establish({ ...session.user.value, two_factor_enabled: value })
}

async function startSetup(): Promise<void> {
  const { ok, value } = await twoFactorForm.run(() => api.post<ApiData<TwoFactorSetup>>('/auth/2fa/enable'))
  if (ok) {
    setup.value = value.data
    code.value = ''
  } else if (twoFactorForm.errorCode.value === 'two_factor_already_enabled') {
    setEnabled(true)
  }
}

async function confirmSetup(): Promise<void> {
  const { ok, value } = await twoFactorForm.run(() => api.post<ApiData<{ recovery_codes: string[] }>>('/auth/2fa/confirm', { code: code.value.trim() }))
  if (ok) {
    recoveryCodes.value = value.data.recovery_codes
    setup.value = null
    code.value = ''
    setEnabled(true)
  } else if (twoFactorForm.errorCode.value === 'two_factor_already_enabled') {
    setup.value = null
    setEnabled(true)
  }
}

function cancelSetup(): void {
  setup.value = null
  code.value = ''
  twoFactorForm.clear()
}

async function copyRecoveryCodes(): Promise<void> {
  try {
    await navigator.clipboard.writeText((recoveryCodes.value ?? []).join('\n'))
    toasts.success(t('security.two_factor.copied'))
  } catch {
    toasts.error(t('security.two_factor.copy_failed'))
  }
}

const disableOpen = ref(false)
const disableForm = useFormSubmit()
const disableCode = ref('')
const disableWithRecovery = ref(false)

function openDisable(): void {
  disableCode.value = ''
  disableWithRecovery.value = false
  disableForm.clear()
  disableOpen.value = true
}

async function disable(): Promise<void> {
  const input = disableWithRecovery.value ? { recovery_code: disableCode.value.trim() } : { code: disableCode.value.trim() }
  const { ok } = await disableForm.run(() => api.post('/auth/2fa/disable', input))
  if (!ok) return
  disableOpen.value = false
  recoveryCodes.value = null
  setEnabled(false)
  toasts.success(t('security.two_factor.disabled'))
}
</script>

<template>
  <div class="flex flex-col gap-[22px]">
    <UiCard :title="t('security.password.title')" :description="t('security.password.text')">
      <form class="flex max-w-xl flex-col gap-5" novalidate data-testid="password-form" @submit.prevent="changePassword">
        <UiNotice v-if="passwordForm.error.value" kind="danger" data-testid="form-error">{{ passwordForm.error.value }}</UiNotice>
        <UiInput v-model="currentPassword" :label="t('security.password.current')" type="password" name="current_password" autocomplete="current-password" dir="ltr" required :error="passwordForm.fieldError('current_password')" />
        <UiInput v-model="newPassword" :label="t('auth.reset.new_password')" type="password" name="password" autocomplete="new-password" dir="ltr" required :hint="t('auth.fields.password_hint')" :error="passwordForm.fieldError('password')" />
        <UiInput v-model="confirmation" :label="t('auth.reset.confirm_password')" type="password" name="password_confirmation" autocomplete="new-password" dir="ltr" required :error="mismatch ? t('auth.fields.password_mismatch') : undefined" />
        <div>
          <UiButton type="submit" :loading="passwordForm.pending.value" data-testid="submit-password">{{ t('security.password.submit') }}</UiButton>
        </div>
      </form>
    </UiCard>

    <UiCard :title="t('security.two_factor.title')" :description="t('security.two_factor.text')" data-testid="two-factor-card">
      <!-- The recovery codes, once. -->
      <div v-if="recoveryCodes" class="flex max-w-xl flex-col gap-4" data-testid="recovery-codes">
        <UiNotice kind="positive" :title="t('security.two_factor.enabled_title')">{{ t('security.two_factor.recovery_text') }}</UiNotice>
        <ul class="ltr-run grid grid-cols-2 gap-2 rounded-tile bg-ground p-4 font-semibold tabular-nums text-ink">
          <li v-for="item in recoveryCodes" :key="item">{{ item }}</li>
        </ul>
        <div class="flex flex-wrap gap-3">
          <UiButton variant="secondary" size="sm" @click="copyRecoveryCodes">{{ t('security.two_factor.copy') }}</UiButton>
          <UiButton size="sm" data-testid="recovery-done" @click="recoveryCodes = null">{{ t('security.two_factor.saved_them') }}</UiButton>
        </div>
      </div>

      <!-- Setting up: scan, then prove it with a first code. -->
      <form v-else-if="setup" class="flex max-w-xl flex-col gap-4" novalidate data-testid="two-factor-setup" @submit.prevent="confirmSetup">
        <p class="text-body text-ink">{{ t('security.two_factor.scan') }}</p>
        <SettingsQrCode :value="setup.otpauth_url" :label="t('security.two_factor.qr_label')" />
        <p class="text-body text-ink">
          {{ t('security.two_factor.secret') }}
          <span class="ltr-run font-bold tracking-wider break-all" data-testid="two-factor-secret">{{ setup.secret }}</span>
        </p>
        <UiNotice v-if="twoFactorForm.error.value" kind="danger" data-testid="form-error">{{ twoFactorForm.error.value }}</UiNotice>
        <UiInput v-model="code" :label="t('auth.two_factor.code')" name="code" autocomplete="one-time-code" inputmode="numeric" dir="ltr" :maxlength="6" required :error="twoFactorForm.fieldError('code')" />
        <div class="flex flex-wrap gap-3">
          <UiButton type="submit" :loading="twoFactorForm.pending.value" data-testid="two-factor-confirm">{{ t('security.two_factor.confirm') }}</UiButton>
          <UiButton variant="secondary" @click="cancelSetup">{{ t('common.cancel') }}</UiButton>
        </div>
      </form>

      <div v-else class="flex flex-col items-start gap-4">
        <p class="text-body">
          <UiStatus :kind="enabled ? 'positive' : 'neutral'" data-testid="two-factor-status">{{ enabled ? t('security.two_factor.on') : t('security.two_factor.off') }}</UiStatus>
        </p>
        <UiNotice v-if="twoFactorForm.error.value" kind="danger">{{ twoFactorForm.error.value }}</UiNotice>
        <UiButton v-if="enabled" variant="secondary" data-testid="two-factor-disable" @click="openDisable">{{ t('security.two_factor.disable') }}</UiButton>
        <UiButton v-else :loading="twoFactorForm.pending.value" data-testid="two-factor-enable" @click="startSetup">{{ t('security.two_factor.enable') }}</UiButton>
      </div>
    </UiCard>

    <UiConfirmDialog
      v-model:open="disableOpen"
      :title="t('security.two_factor.disable_title')"
      :message="t('security.two_factor.disable_text')"
      :confirm-label="t('security.two_factor.disable')"
      danger
      :pending="disableForm.pending.value"
      :error="disableForm.error.value"
      :confirm-disabled="!disableCode.trim()"
      @confirm="disable"
    >
      <UiInput
        v-model="disableCode"
        :label="disableWithRecovery ? t('auth.two_factor.recovery_code') : t('auth.two_factor.code')"
        :name="disableWithRecovery ? 'recovery_code' : 'code'"
        :autocomplete="disableWithRecovery ? 'off' : 'one-time-code'"
        :inputmode="disableWithRecovery ? 'text' : 'numeric'"
        dir="ltr"
      />
      <div>
        <UiButton variant="link" @click="((disableWithRecovery = !disableWithRecovery), (disableCode = ''))">
          {{ disableWithRecovery ? t('auth.two_factor.use_code') : t('auth.two_factor.use_recovery') }}
        </UiButton>
      </div>
    </UiConfirmDialog>
  </div>
</template>
