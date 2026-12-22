<script setup lang="ts">
import type { ApiData, Locale, User } from '~/types/api'

// The signed-in user's profile (PATCH /me): name, phone, language, timezone and the currency of totals across
// workspaces. Changing the language also moves the app to that language.
const { t, locale } = useI18n()
const switchLocalePath = useSwitchLocalePath()
const api = useApi()
const session = useSession()
const toasts = useToasts()
const form = useFormSubmit()

useHead({ title: () => t('settings.sections.profile') })

const user = session.user.value
const name = ref(user?.name ?? '')
const phone = ref(user?.phone ?? '')
const language = ref<string>(user?.locale ?? locale.value)
const timezone = ref(user?.timezone ?? '')
const displayCurrency = ref(user?.display_currency ?? '')

const languages = computed(() => [
  { value: 'ar', label: t('languages.ar') },
  { value: 'en', label: t('languages.en') },
])
const timezones = computed(() => withCurrent(timezoneChoices(), timezone.value))
const currencies = computed(() => withCurrent(currencyChoices(locale.value), displayCurrency.value))

async function save(): Promise<void> {
  const { ok, value } = await form.run(() =>
    api.patch<ApiData<User>>('/me', {
      name: name.value.trim(),
      phone: phone.value.trim() || null,
      locale: language.value,
      timezone: timezone.value,
      display_currency: displayCurrency.value,
    }),
  )
  if (!ok) return
  session.establish(value.data)
  toasts.success(t('common.saved'))
  if (value.data.locale !== locale.value) await navigateTo(switchLocalePath(value.data.locale as Locale))
}
</script>

<template>
  <UiCard :title="t('settings.sections.profile')" :description="t('profile.text')">
    <form class="flex max-w-xl flex-col gap-5" novalidate data-testid="profile-form" @submit.prevent="save">
      <UiNotice v-if="form.error.value" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>
      <UiInput v-model="name" :label="t('auth.fields.name')" name="name" autocomplete="name" :maxlength="100" required :error="form.fieldError('name')" />
      <UiInput :model-value="session.user.value?.email ?? ''" :label="t('auth.fields.email')" type="email" name="email" dir="ltr" readonly :hint="session.user.value?.email_verified ? t('profile.email_verified') : t('profile.email_unverified')" />
      <UiInput v-model="phone" :label="t('profile.phone')" type="tel" name="phone" autocomplete="tel" inputmode="tel" dir="ltr" :maxlength="32" :error="form.fieldError('phone')" />
      <UiSelect v-model="language" :label="t('profile.language')" :options="languages" name="locale" :hint="t('profile.language_hint')" :error="form.fieldError('locale')" />
      <UiSelect v-model="timezone" :label="t('workspaces.fields.timezone')" :options="timezones" name="timezone" :error="form.fieldError('timezone')" />
      <UiSelect v-model="displayCurrency" :label="t('profile.display_currency')" :options="currencies" name="display_currency" :hint="t('profile.display_currency_hint')" :error="form.fieldError('display_currency')" />
      <div>
        <UiButton type="submit" :loading="form.pending.value" data-testid="submit">{{ t('common.save') }}</UiButton>
      </div>
    </form>
  </UiCard>
</template>
