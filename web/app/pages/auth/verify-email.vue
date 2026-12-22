<script setup lang="ts">
import type { ApiData, User } from '~/types/api'

// Confirm the email address from the emailed link, /auth/verify-email?token=… (POST /auth/email/verify). Works
// for a guest too, since the link may open in a browser that is not signed in. Without a token it is the "check
// your inbox" screen. Sending the link again (POST /auth/email/resend) needs a signed-in user.
definePageMeta({ layout: 'auth' })

const { t } = useI18n()
const route = useRoute()
const localePath = useLocalePath()
const api = useApi()
const session = useSession()
const describe = useApiErrorMessage()
const resendForm = useFormSubmit()

useHead({ title: () => t('auth.verify.title') })

const token = computed(() => (typeof route.query.token === 'string' ? route.query.token : ''))
const state = ref<'checking' | 'verified' | 'invalid' | 'failed' | 'waiting'>(token.value ? 'checking' : 'waiting')
const failure = ref<string | null>(null)
const resent = ref(false)

async function verify(): Promise<void> {
  state.value = 'checking'
  failure.value = null
  // Whether somebody is signed in decides what the screen offers next; a failure here only means "guest".
  await session.load().catch(() => null)
  if (!token.value) {
    state.value = session.user.value?.email_verified ? 'verified' : 'waiting'
    return
  }
  try {
    const { data } = await api.post<ApiData<User>>('/auth/email/verify', { token: token.value }, { guest: true })
    if (session.user.value?.id === data.id) session.establish(data)
    state.value = 'verified'
  } catch (error) {
    if (isApiError(error) && error.is('verification_link_invalid', 'validation_failed')) {
      // A link used twice lands here as well: say "confirmed" when the signed-in account already is.
      state.value = session.user.value?.email_verified ? 'verified' : 'invalid'
    } else {
      failure.value = describe(error)
      state.value = 'failed'
    }
  }
}

async function resend(): Promise<void> {
  resent.value = (await resendForm.run(() => api.post('/auth/email/resend'))).ok
}

onMounted(verify)
</script>

<template>
  <div>
    <AuthHeading :title="t('auth.verify.title')" />

    <UiSkeleton v-if="state === 'checking'" shape="text" />

    <UiNotice v-else-if="state === 'verified'" kind="positive" data-testid="verify-done">
      {{ t('auth.verify.done') }}
      <template #action>
        <UiButton size="sm" :to="session.user.value ? localePath('/app') : localePath('/auth/sign-in')">
          {{ session.user.value ? t('auth.verify.continue') : t('auth.sign_in.submit') }}
        </UiButton>
      </template>
    </UiNotice>

    <UiErrorState v-else-if="state === 'failed'" :message="failure ?? undefined" @retry="verify" />

    <div v-else class="flex flex-col gap-4">
      <UiNotice v-if="state === 'invalid'" kind="danger" data-testid="verify-invalid">{{ t('auth.verify.invalid') }}</UiNotice>
      <p v-else class="text-body text-ink" data-testid="verify-waiting">
        {{ session.user.value ? t('auth.verify.waiting', { email: session.user.value.email }) : t('auth.verify.waiting_guest') }}
      </p>

      <template v-if="session.user.value">
        <UiNotice v-if="resent" kind="positive" data-testid="verify-resent">{{ t('auth.verify.resent') }}</UiNotice>
        <UiNotice v-if="resendForm.error.value" kind="danger">{{ resendForm.error.value }}</UiNotice>
        <div class="flex flex-wrap gap-3">
          <UiButton :loading="resendForm.pending.value" data-testid="resend-verification" @click="resend">{{ t('auth.verify.resend') }}</UiButton>
          <UiButton variant="secondary" :to="localePath('/app')">{{ t('auth.verify.continue') }}</UiButton>
        </div>
      </template>
      <template v-else>
        <p class="text-body text-muted">{{ t('auth.verify.sign_in_to_resend') }}</p>
        <div>
          <UiButton :to="localePath({ path: '/auth/sign-in', query: { redirect: localePath('/auth/verify-email') } })">{{ t('auth.sign_in.submit') }}</UiButton>
        </div>
      </template>
    </div>
  </div>
</template>
