<script setup lang="ts">
// A reminder while the email address is not confirmed yet, with "send the link again" (POST /auth/email/resend).
const { t } = useI18n()
const session = useSession()
const api = useApi()
const form = useFormSubmit()
const sent = ref(false)

async function resend(): Promise<void> {
  sent.value = (await form.run(() => api.post('/auth/email/resend'))).ok
}
</script>

<template>
  <UiNotice v-if="session.user.value && !session.user.value.email_verified" kind="attention" :title="t('auth.verify.reminder_title')" class="mb-[22px]" data-testid="email-notice">
    <span>{{ t('auth.verify.reminder', { email: session.user.value.email }) }}</span>
    <p v-if="sent" class="mt-1 font-semibold text-positive" role="status">{{ t('auth.verify.resent') }}</p>
    <p v-if="form.error.value" class="mt-1 font-semibold text-danger">{{ form.error.value }}</p>
    <template #action>
      <UiButton variant="secondary" size="sm" :loading="form.pending.value" data-testid="resend-verification" @click="resend">{{ t('auth.verify.resend') }}</UiButton>
    </template>
  </UiNotice>
</template>
