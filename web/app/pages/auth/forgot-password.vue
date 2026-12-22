<script setup lang="ts">
// Ask for a password reset link (POST /auth/password/forgot). The API answers the same whether or not the address
// has an account, and so does this screen.
definePageMeta({ layout: 'auth', middleware: 'guest' })

const { t } = useI18n()
const localePath = useLocalePath()
const api = useApi()
const form = useFormSubmit()

useHead({ title: () => t('auth.forgot.title') })

const email = ref('')
const sent = ref(false)

async function send(): Promise<void> {
  sent.value = (await form.run(() => api.post('/auth/password/forgot', { email: email.value.trim() }, { guest: true }))).ok
}
</script>

<template>
  <div>
    <AuthHeading :title="t('auth.forgot.title')" :text="t('auth.forgot.text')" />
    <UiNotice v-if="sent" kind="positive" data-testid="forgot-sent">{{ t('auth.forgot.sent', { email }) }}</UiNotice>
    <form v-else class="flex flex-col gap-5" novalidate data-testid="forgot-form" @submit.prevent="send">
      <UiNotice v-if="form.error.value" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>
      <UiInput v-model="email" :label="t('auth.fields.email')" type="email" name="email" autocomplete="username" inputmode="email" dir="ltr" required :error="form.fieldError('email')" />
      <UiButton type="submit" block :loading="form.pending.value" data-testid="submit">{{ t('auth.forgot.submit') }}</UiButton>
    </form>
    <p class="mt-6">
      <UiButton variant="link" :to="localePath('/auth/sign-in')">{{ t('auth.back_to_sign_in') }}</UiButton>
    </p>
  </div>
</template>
