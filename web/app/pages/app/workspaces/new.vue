<script setup lang="ts">
import type { Locale, WorkspaceType } from '~/types/api'

// Create a workspace (POST /workspaces): the user becomes its owner and the app opens it. Also where a user who
// has no workspace yet lands, until the onboarding flow (a later work package) takes that place.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const session = useSession()
const workspaces = useWorkspaces()
const form = useFormSubmit()

useHead({ title: () => t('workspaces.create.title') })

const type = ref<WorkspaceType>('personal')
const name = ref('')
// Empty means "the API's default": the user's display currency, Egypt, the user's timezone and language.
const baseCurrency = ref(session.user.value?.display_currency ?? '')
const country = ref('')
const timezone = ref(session.user.value?.timezone ?? '')
const language = ref<string>(locale.value)

const currencies = computed(() => withCurrent(currencyChoices(locale.value), baseCurrency.value))
const countries = computed(() => countryChoices(locale.value))
const timezones = computed(() => withCurrent(timezoneChoices(), timezone.value))
const languages = computed(() => [
  { value: 'ar', label: t('languages.ar') },
  { value: 'en', label: t('languages.en') },
])
const first = computed(() => workspaces.loaded.value && workspaces.list.value.length === 0)

async function create(): Promise<void> {
  const { ok } = await form.run(() =>
    workspaces.create({
      type: type.value,
      name: name.value.trim(),
      base_currency: baseCurrency.value || null,
      country: country.value || null,
      timezone: timezone.value || null,
      locale: (language.value as Locale) || null,
    }),
  )
  if (ok) await navigateTo(localePath('/app'))
}
</script>

<template>
  <div class="max-w-xl">
    <UiPageHeader :title="t('workspaces.create.title')" />
    <p class="mb-5 text-body text-muted">{{ first ? t('workspaces.create.first_text') : t('workspaces.create.text') }}</p>

    <form class="flex flex-col gap-5" novalidate data-testid="workspace-form" @submit.prevent="create">
      <UiNotice v-if="form.error.value" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>

      <fieldset>
        <legend class="mb-2 text-body font-semibold text-ink">{{ t('workspaces.fields.type') }}</legend>
        <div class="grid gap-3 sm:grid-cols-2">
          <label
            v-for="option in ['personal', 'business'] as const"
            :key="option"
            class="flex min-h-12 cursor-pointer items-start gap-3 rounded-button border p-4 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary"
            :class="type === option ? 'border-primary bg-primary-soft' : 'border-line bg-ground'"
          >
            <input v-model="type" type="radio" name="type" :value="option" class="mt-1 size-5 accent-primary">
            <span>
              <span class="block text-body font-bold text-ink">{{ t(`workspaces.types.${option}`) }}</span>
              <span class="block text-caption text-muted">{{ t(`workspaces.type_hints.${option}`) }}</span>
            </span>
          </label>
        </div>
        <p v-if="form.fieldError('type')" class="mt-1 text-caption font-semibold text-danger" role="alert">{{ form.fieldError('type') }}</p>
      </fieldset>

      <UiInput v-model="name" :label="t('workspaces.fields.name')" name="name" :maxlength="100" required :error="form.fieldError('name')" />
      <UiSelect
        v-model="baseCurrency"
        :label="t('workspaces.fields.base_currency')"
        :options="currencies"
        :placeholder="t('workspaces.fields.default_choice')"
        name="base_currency"
        :hint="t('workspaces.fields.base_currency_hint')"
        :error="form.fieldError('base_currency')"
      />
      <UiSelect v-model="country" :label="t('workspaces.fields.country')" :options="countries" :placeholder="t('workspaces.fields.default_choice')" name="country" :error="form.fieldError('country')" />
      <UiSelect
        v-model="timezone"
        :label="t('workspaces.fields.timezone')"
        :options="timezones"
        :placeholder="t('workspaces.fields.default_choice')"
        name="timezone"
        :hint="t('workspaces.fields.timezone_hint')"
        :error="form.fieldError('timezone')"
      />
      <UiSelect v-model="language" :label="t('workspaces.fields.locale')" :options="languages" name="locale" :hint="t('workspaces.fields.locale_hint')" :error="form.fieldError('locale')" />

      <div class="flex flex-wrap gap-3">
        <UiButton type="submit" :loading="form.pending.value" data-testid="submit">{{ t('workspaces.create.submit') }}</UiButton>
        <UiButton v-if="!first" variant="secondary" :to="localePath('/app')">{{ t('common.cancel') }}</UiButton>
      </div>
    </form>
  </div>
</template>
