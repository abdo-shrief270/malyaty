<script setup lang="ts">
import type { Locale, Persona } from '~/types/api'

// Create a workspace (POST /workspaces): the user becomes its owner and the app opens it, at the first step a layer has
// for it. Also where a user who has no workspace yet lands: who it is for is all that has to be chosen, the rest has an
// answer already.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const session = useSession()
const workspaces = useWorkspaces()
const form = useFormSubmit()

const personas: Persona[] = ['essentials', 'freelancer', 'business']
const persona = ref<Persona>('essentials')
// A name of ours until somebody writes their own. A company has one of its own.
const ownName = ref<string | null>(null)
const name = computed({
  get: () => ownName.value ?? (persona.value === 'business' ? '' : t(`workspaces.names.${persona.value}`)),
  set: (value) => (ownName.value = value),
})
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
// Kept while the new one opens, when it is not the first any more.
const first = workspaces.loaded.value && workspaces.list.value.length === 0
const title = computed(() => t(first ? 'workspaces.create.first_title' : 'workspaces.create.title'))
useHead({ title })

const moreId = useId()
const moreOpen = ref(false)
// What is wrong has to be seen.
watch(form.fieldErrors, (fields) => {
  if (['country', 'timezone', 'locale'].some((field) => fields[field])) moreOpen.value = true
})

async function create(): Promise<void> {
  const { ok } = await form.run(() =>
    workspaces.create({
      type: persona.value === 'business' ? 'business' : 'personal',
      persona: persona.value,
      name: name.value.trim(),
      base_currency: baseCurrency.value || null,
      country: country.value || null,
      timezone: timezone.value || null,
      locale: (language.value as Locale) || null,
    }),
  )
  if (ok) await navigateTo(localePath(firstStepPath()))
}
</script>

<template>
  <div class="max-w-2xl">
    <UiPageHeader :title="title" />
    <p class="mb-5 text-body text-muted">{{ t(first ? 'workspaces.create.first_text' : 'workspaces.create.text') }}</p>

    <form class="flex flex-col gap-5" novalidate data-testid="workspace-form" @submit.prevent="create">
      <UiNotice v-if="form.error.value" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>

      <PersonaChoice v-model="persona" :personas="personas" :label="t('workspaces.fields.persona')" :error="form.fieldError('persona') ?? form.fieldError('type')" />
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
      <div>
        <button type="button" class="inline-flex min-h-11 items-center gap-1.5 text-button text-primary hover:text-primary-strong" :aria-expanded="moreOpen" :aria-controls="moreId" data-testid="more-choices" @click="moreOpen = !moreOpen">
          {{ t('workspaces.create.more') }}
          <UiIcon name="chevron-down" :size="20" class="transition-transform motion-reduce:transition-none" :class="{ 'rotate-180': moreOpen }" />
        </button>
        <div v-show="moreOpen" :id="moreId" class="mt-3 flex flex-col gap-5">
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
        </div>
      </div>

      <div class="flex flex-wrap gap-3">
        <UiButton type="submit" :loading="form.pending.value" data-testid="submit">{{ t(first ? 'workspaces.create.first_submit' : 'workspaces.create.submit') }}</UiButton>
        <UiButton v-if="!first" variant="secondary" :to="localePath('/app')">{{ t('common.cancel') }}</UiButton>
      </div>
    </form>
  </div>
</template>
