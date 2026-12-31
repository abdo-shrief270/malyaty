<script setup lang="ts">
import type { User } from '~/types/api'

// Sign in (POST /auth/login), with the two-factor step when the account has it on (POST /auth/2fa/challenge).
// `?redirect=` carries the page to return to, so /app, /admin and an invitation all sign in here.
definePageMeta({ layout: 'auth', middleware: 'guest' })

const { t } = useI18n()
const route = useRoute()
const localePath = useLocalePath()
const session = useSession()
const form = useFormSubmit()

useHead({ title: () => t('auth.sign_in.title') })

const email = ref(typeof route.query.email === 'string' ? route.query.email : '')
const password = ref('')
// On a phone's home screen people expect to stay signed in, as in any app; in a browser they ask for it.
const remember = ref(isInstalledApp())

// Step two: the password was right and the second factor is owed.
const challenge = ref<string | null>(null)
const code = ref('')
const useRecoveryCode = ref(false)
// `session=ended` comes from useSession().expire(), which leaves the page that was open with a full page load, and
// `session=deleted` from the page where the account was deleted.
const notice = ref<string | null>(route.query.session === 'ended' ? t('auth.session_ended') : route.query.session === 'deleted' ? t('auth.account_deleted') : null)
const stepTwo = ref<HTMLElement | null>(null)

// Keep the return path (and an invited address) when moving between sign in and register.
const carried = computed(() => ({
  ...(route.query.redirect ? { redirect: route.query.redirect } : {}),
  ...(email.value ? { email: email.value } : {}),
}))

async function enter(user: User): Promise<void> {
  // Without a return path the product opens in the language saved on the account.
  await navigateTo(safeRedirect(route.query.redirect, localePath('/app', user.locale)))
}

async function signIn(): Promise<void> {
  notice.value = null
  const { ok, value } = await form.run(() => session.login({ email: email.value.trim(), password: password.value, remember: remember.value }))
  if (!ok) return
  if (value.two_factor_required && value.challenge) {
    challenge.value = value.challenge
    password.value = ''
    await nextTick()
    stepTwo.value?.querySelector('input')?.focus()
    return
  }
  if (value.user) await enter(value.user)
}

async function answer(): Promise<void> {
  if (!challenge.value) return
  const { ok, value } = await form.run(() => session.answerChallenge(challenge.value as string, twoFactorAnswer(code.value, useRecoveryCode.value)))
  if (!ok) {
    // Too slow, or five wrong codes: the challenge is over and sign-in starts again.
    if (form.errorCode.value === 'two_factor_challenge_expired') startOver(form.error.value)
    return
  }
  if (value.user) await enter(value.user)
}

function startOver(message: string | null = null): void {
  challenge.value = null
  code.value = ''
  useRecoveryCode.value = false
  form.clear()
  notice.value = message
}
</script>

<template>
  <div>
    <template v-if="!challenge">
      <AuthHeading :title="t('auth.sign_in.title')" :text="t('auth.sign_in.text')" />
      <form class="flex flex-col gap-5" novalidate data-testid="sign-in-form" @submit.prevent="signIn">
        <UiNotice v-if="notice" kind="attention" data-testid="sign-in-notice">{{ notice }}</UiNotice>
        <UiNotice v-if="form.error.value" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>
        <UiInput v-model="email" :label="t('auth.fields.email')" type="email" name="email" autocomplete="username" inputmode="email" dir="ltr" required :error="form.fieldError('email')" />
        <UiInput v-model="password" :label="t('auth.fields.password')" type="password" name="password" autocomplete="current-password" dir="ltr" required :error="form.fieldError('password')" />
        <div class="flex flex-wrap items-center justify-between gap-2">
          <UiCheckbox v-model="remember" :label="t('auth.sign_in.remember')" name="remember" />
          <UiButton variant="link" :to="localePath('/auth/forgot-password')">{{ t('auth.sign_in.forgot') }}</UiButton>
        </div>
        <UiButton type="submit" block :loading="form.pending.value" data-testid="submit">{{ t('auth.sign_in.submit') }}</UiButton>
      </form>
      <p class="mt-6 text-body text-muted">
        {{ t('auth.sign_in.no_account') }}
        <NuxtLink :to="localePath({ path: '/auth/register', query: carried })" class="font-bold text-primary hover:text-primary-strong" data-testid="to-register">{{ t('auth.sign_in.register') }}</NuxtLink>
      </p>
    </template>

    <template v-else>
      <AuthHeading :title="t('auth.two_factor.title')" :text="useRecoveryCode ? t('auth.two_factor.recovery_text') : t('auth.two_factor.text')" />
      <form ref="stepTwo" class="flex flex-col gap-5" novalidate data-testid="two-factor-form" @submit.prevent="answer">
        <UiNotice v-if="form.error.value" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>
        <UiCodeInput v-model="code" :recovery="useRecoveryCode" required :error="form.fieldError(useRecoveryCode ? 'recovery_code' : 'code')" />
        <UiButton type="submit" block :loading="form.pending.value" data-testid="submit">{{ t('auth.two_factor.submit') }}</UiButton>
        <div class="flex flex-wrap items-center justify-between gap-2">
          <UiButton variant="link" data-testid="toggle-recovery" @click="((useRecoveryCode = !useRecoveryCode), (code = ''), form.clear())">
            {{ useRecoveryCode ? t('auth.two_factor.use_code') : t('auth.two_factor.use_recovery') }}
          </UiButton>
          <UiButton variant="link" @click="startOver()">{{ t('auth.two_factor.start_over') }}</UiButton>
        </div>
      </form>
    </template>
  </div>
</template>
