<script setup lang="ts">
// Mail to a client goes out only for somebody whose own address is confirmed: says so, and sends the link again
// (POST /auth/email/resend).
const { t } = useI18n()
const { user } = useSession()
const api = useApi()
const form = useFormSubmit()
const sent = ref(false)

async function resend(): Promise<void> {
  sent.value = (await form.run(() => api.post('/auth/email/resend'))).ok
}
</script>

<template>
  <UiNotice kind="attention" :title="t('invoices.send.verify.title')" data-testid="verify">
    {{ t('invoices.send.verify.text', { email: isolate(user?.email) }) }}
    <p v-if="sent" role="status" class="mt-1 font-semibold text-positive">{{ t('invoices.send.verify.resent') }}</p>
    <p v-if="form.error.value" class="mt-1 font-semibold text-danger">{{ form.error.value }}</p>
    <template #action><UiButton variant="secondary" size="sm" :loading="form.pending.value" data-testid="verify-resend" @click="resend">{{ t('invoices.send.verify.resend') }}</UiButton></template>
  </UiNotice>
</template>
