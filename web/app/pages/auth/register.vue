<script setup lang="ts">
// Create an account (POST /auth/register). The answer signs the browser in and the API emails the confirmation
// link; the account starts in the language of this page and the timezone of this browser.
definePageMeta({ layout: 'auth', middleware: 'guest' })

const { t, locale } = useI18n()
const route = useRoute()
const localePath = useLocalePath()
const session = useSession()
const form = useFormSubmit()

useHead({ title: () => t('auth.register.title') })

const name = ref('')
const email = ref(typeof route.query.email === 'string' ? route.query.email : '')
const password = ref('')

const carried = computed(() => ({
  ...(route.query.redirect ? { redirect: route.query.redirect } : {}),
  ...(email.value ? { email: email.value } : {}),
}))

function browserTimezone(): string | undefined {
  try {
    return Intl.DateTimeFormat().resolvedOptions().timeZone || undefined
  } catch {
    return undefined
  }
}

async function register(): Promise<void> {
  const { ok } = await form.run(() =>
    session.register({ name: name.value.trim(), email: email.value.trim(), password: password.value, locale: locale.value, timezone: browserTimezone() }),
  )
  if (ok) await navigateTo(safeRedirect(route.query.redirect, localePath('/app')))
}
</script>

<template>
  <div>
    <AuthHeading :title="t('auth.register.title')" :text="t('auth.register.text')" />
    <form class="flex flex-col gap-5" novalidate data-testid="register-form" @submit.prevent="register">
      <UiNotice v-if="form.error.value" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>
      <UiInput v-model="name" :label="t('auth.fields.name')" name="name" autocomplete="name" :maxlength="100" required :error="form.fieldError('name')" />
      <UiInput v-model="email" :label="t('auth.fields.email')" type="email" name="email" autocomplete="username" inputmode="email" dir="ltr" required :error="form.fieldError('email')" />
      <UiInput
        v-model="password"
        :label="t('auth.fields.password')"
        type="password"
        name="password"
        autocomplete="new-password"
        dir="ltr"
        required
        :hint="t('auth.fields.password_hint')"
        :error="form.fieldError('password')"
      />
      <UiButton type="submit" block :loading="form.pending.value" data-testid="submit">{{ t('auth.register.submit') }}</UiButton>
    </form>
    <p class="mt-6 text-body text-muted">
      {{ t('auth.register.have_account') }}
      <NuxtLink :to="localePath({ path: '/auth/sign-in', query: carried })" class="font-bold text-primary hover:text-primary-strong" data-testid="to-sign-in">{{ t('auth.register.sign_in') }}</NuxtLink>
    </p>
  </div>
</template>
