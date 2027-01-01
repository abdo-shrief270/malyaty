<script setup lang="ts">
import type { ApiData, Invitation, Workspace } from '~/types/api'

// An invitation link, /invites/{token}. A guest sees who invites them to what (GET /invites/{token}) and is led
// through sign-in or registration and back here; a signed-in user accepts (POST /invites/{token}/accept).
// Accepting needs a verified email that is the invited address: the two refusals (`403 email_not_verified`,
// `403 invite_email_mismatch`) each get their own guidance.
definePageMeta({ layout: 'auth' })

const { t } = useI18n()
const route = useRoute()
const localePath = useLocalePath()
const api = useApi()
const session = useSession()
const workspaces = useWorkspaces()
const form = useFormSubmit()
const resendForm = useFormSubmit()

useHead({ title: () => t('invites.title') })

const token = computed(() => String(route.params.token ?? ''))
const here = computed(() => localePath(`/invites/${token.value}`))

const invitation = useLoad(async () => {
  // Who is looking decides the buttons; a failure of this probe only means "guest".
  await session.load().catch(() => null)
  return (await api.get<ApiData<Invitation>>(`/invites/${encodeURIComponent(token.value)}`, { guest: true })).data
})

// Unknown, used, withdrawn or expired: one message for all of them.
const gone = computed(() => {
  const error = invitation.error.value
  return (isApiError(error) && error.is('not_found', 'invite_invalid')) || form.errorCode.value === 'invite_invalid'
})

const resent = ref(false)
const authQuery = computed(() => ({
  redirect: here.value,
  ...(invitation.data.value?.invited_email ? { email: invitation.data.value.invited_email } : {}),
}))

async function open(workspace: Workspace): Promise<void> {
  await workspaces.load(true)
  workspaces.upsert(workspace)
  await workspaces.switchTo(workspace.id)
  await navigateTo(localePath('/app'))
}

async function accept(): Promise<void> {
  const { ok, value } = await form.run(() => api.post<ApiData<Workspace>>(`/invites/${encodeURIComponent(token.value)}/accept`))
  if (ok) await open(value.data)
}

async function resend(): Promise<void> {
  resent.value = (await resendForm.run(() => api.post('/auth/email/resend'))).ok
}

async function useOtherAccount(): Promise<void> {
  // Signing out leaves with a full page load; this address is where the sign-in screen then leads back to.
  await prepareSignOut()
  try {
    await api.post('/auth/logout', undefined, { guest: true, changesSession: true })
  } catch {
    // Already signed out is fine.
  }
  session.clear()
  hardNavigate(localePath({ path: '/auth/sign-in', query: authQuery.value }))
}
</script>

<template>
  <div>
    <AuthHeading :title="t('invites.title')" />

    <UiSkeleton v-if="invitation.pending.value" shape="card" />

    <UiNotice v-else-if="gone" kind="danger" data-testid="invite-gone">
      {{ t('invites.gone') }}
      <template #action>
        <UiButton variant="secondary" size="sm" :to="session.user.value ? localePath('/app') : localePath('/auth/sign-in')">
          {{ session.user.value ? t('invites.open_app') : t('auth.sign_in.submit') }}
        </UiButton>
      </template>
    </UiNotice>

    <UiErrorState v-else-if="invitation.error.value" :error="invitation.error.value" @retry="invitation.reload()" />

    <div v-else-if="invitation.data.value" class="flex flex-col gap-5">
      <UiCard data-testid="invite-preview">
        <div class="flex items-center gap-3">
          <UiAvatar :name="invitation.data.value.workspace.name" />
          <div class="min-w-0">
            <p class="text-workspace break-words text-ink" data-testid="invite-workspace">{{ invitation.data.value.workspace.name }}</p>
            <p class="text-caption text-muted">{{ t(`workspaces.types.${invitation.data.value.workspace.type}`) }}</p>
          </div>
        </div>
        <p class="mt-4 text-body text-ink">
          {{
            invitation.data.value.invited_by
              ? t('invites.text_by', { inviter: invitation.data.value.invited_by, role: invitation.data.value.role.name })
              : t('invites.text', { role: invitation.data.value.role.name })
          }}
        </p>
        <p v-if="invitation.data.value.invited_email" class="mt-1 text-caption text-muted">
          {{ t('invites.sent_to') }} <span class="ltr-run font-semibold">{{ invitation.data.value.invited_email }}</span>
        </p>
      </UiCard>

      <!-- A guest: sign in or create the account, then come back here. -->
      <template v-if="!session.user.value">
        <p class="text-body text-muted">{{ t('invites.guest_text') }}</p>
        <div class="flex flex-wrap gap-3">
          <UiButton :to="localePath({ path: '/auth/sign-in', query: authQuery })" data-testid="invite-sign-in">{{ t('auth.sign_in.submit') }}</UiButton>
          <UiButton variant="secondary" :to="localePath({ path: '/auth/register', query: authQuery })" data-testid="invite-register">{{ t('auth.register.submit') }}</UiButton>
        </div>
      </template>

      <template v-else>
        <!-- The address of the account is not confirmed yet. -->
        <UiNotice v-if="form.errorCode.value === 'email_not_verified'" kind="attention" :title="t('invites.not_verified_title')" data-testid="invite-not-verified">
          {{ t('invites.not_verified', { email: session.user.value.email }) }}
          <p v-if="resent" class="mt-1 font-semibold text-positive" role="status">{{ t('auth.verify.resent') }}</p>
          <p v-if="resendForm.error.value" class="mt-1 font-semibold text-danger">{{ resendForm.error.value }}</p>
          <template #action>
            <UiButton variant="secondary" size="sm" :loading="resendForm.pending.value" data-testid="resend-verification" @click="resend">{{ t('auth.verify.resend') }}</UiButton>
          </template>
        </UiNotice>

        <!-- Signed in with another address than the invited one. -->
        <UiNotice v-else-if="form.errorCode.value === 'invite_email_mismatch'" kind="attention" :title="t('invites.mismatch_title')" data-testid="invite-mismatch">
          {{
            invitation.data.value.invited_email
              ? t('invites.mismatch', { invited: invitation.data.value.invited_email, current: session.user.value.email })
              : t('invites.mismatch_unknown', { current: session.user.value.email })
          }}
          <template #action>
            <UiButton variant="secondary" size="sm" data-testid="invite-other-account" @click="useOtherAccount">{{ t('invites.use_other_account') }}</UiButton>
          </template>
        </UiNotice>

        <UiNotice v-else-if="form.errorCode.value === 'already_member'" kind="info" data-testid="invite-already-member">
          {{ t('invites.already_member') }}
          <template #action>
            <UiButton size="sm" :to="localePath('/app')">{{ t('invites.open_app') }}</UiButton>
          </template>
        </UiNotice>

        <UiNotice v-else-if="form.error.value" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>

        <p class="text-caption text-muted">{{ t('invites.signed_in_as') }} <span class="ltr-run font-semibold">{{ session.user.value.email }}</span></p>
        <div class="flex flex-wrap gap-3">
          <UiButton :loading="form.pending.value" data-testid="invite-accept" @click="accept">
            {{ form.errorCode.value === 'email_not_verified' ? t('invites.accept_after_verifying') : t('invites.accept') }}
          </UiButton>
        </div>
      </template>
    </div>
  </div>
</template>
