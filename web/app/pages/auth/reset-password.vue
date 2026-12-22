<script setup lang="ts">
// Choose a new password from the emailed link, /auth/reset-password?token=…&email=… (POST /auth/password/reset).
// The API signs every session and device out, so the next step is signing in.
definePageMeta({ layout: 'auth' })

const { t } = useI18n()
const route = useRoute()
const localePath = useLocalePath()
const api = useApi()
const form = useFormSubmit()

useHead({ title: () => t('auth.reset.title') })

const token = computed(() => (typeof route.query.token === 'string' ? route.query.token : ''))
const email = computed(() => (typeof route.query.email === 'string' ? route.query.email : ''))
const password = ref('')
const confirmation = ref('')
const mismatch = ref(false)
const done = ref(false)

// A link without its two parts, or one the API refuses as wrong or expired.
const linkInvalid = computed(() => !token.value || !email.value || form.errorCode.value === 'reset_link_invalid')

async function reset(): Promise<void> {
  mismatch.value = password.value !== confirmation.value
  if (mismatch.value) return
  done.value = (await form.run(() => api.post('/auth/password/reset', { email: email.value, token: token.value, password: password.value }, { guest: true }))).ok
}
</script>

<template>
  <div>
    <AuthHeading :title="t('auth.reset.title')" :text="linkInvalid || done ? undefined : t('auth.reset.text', { email })" />

    <UiNotice v-if="done" kind="positive" data-testid="reset-done">
      {{ t('auth.reset.done') }}
      <template #action>
        <UiButton size="sm" :to="localePath({ path: '/auth/sign-in', query: { email } })">{{ t('auth.sign_in.submit') }}</UiButton>
      </template>
    </UiNotice>

    <UiNotice v-else-if="linkInvalid" kind="danger" data-testid="reset-invalid">
      {{ t('auth.reset.invalid') }}
      <template #action>
        <UiButton variant="secondary" size="sm" :to="localePath('/auth/forgot-password')">{{ t('auth.reset.ask_again') }}</UiButton>
      </template>
    </UiNotice>

    <form v-else class="flex flex-col gap-5" novalidate data-testid="reset-form" @submit.prevent="reset">
      <UiNotice v-if="form.error.value" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>
      <UiInput
        v-model="password"
        :label="t('auth.reset.new_password')"
        type="password"
        name="password"
        autocomplete="new-password"
        dir="ltr"
        required
        :hint="t('auth.fields.password_hint')"
        :error="form.fieldError('password')"
      />
      <UiInput
        v-model="confirmation"
        :label="t('auth.reset.confirm_password')"
        type="password"
        name="password_confirmation"
        autocomplete="new-password"
        dir="ltr"
        required
        :error="mismatch ? t('auth.fields.password_mismatch') : undefined"
      />
      <UiButton type="submit" block :loading="form.pending.value" data-testid="submit">{{ t('auth.reset.submit') }}</UiButton>
    </form>
  </div>
</template>
