<script setup lang="ts">
// Help: how to reach us, common questions, and how to delete an account. Both app stores link here, and Google Play asks
// for a public address that explains the deletion: /support#delete-account.
definePageMeta({ layout: 'site' })

const { t } = useI18n()
const questions = ['email', 'password', 'device', 'balance', 'bank', 'phone']

useSitePage(() => t('site.support.title'), () => t('site.support.description'))
</script>

<template>
  <div class="mx-auto flex w-full max-w-3xl flex-col gap-[22px] px-5 pt-6 pb-16 lg:px-8 lg:pt-12">
    <h1 class="text-page-title text-ink" data-testid="support-title">{{ t('site.support.title') }}</h1>
    <UiCard :title="t('site.support.contact_title')">
      <div class="flex flex-col gap-2">
        <SiteContact />
        <p class="text-body text-muted">{{ t('site.support.contact_text') }}</p>
      </div>
    </UiCard>
    <UiCard :title="t('site.support.questions_title')">
      <details v-for="key in questions" :key="key" class="border-b border-line py-1 last:border-b-0">
        <summary class="flex min-h-11 cursor-pointer items-center text-row text-ink">{{ t(`site.support.questions.${key}.title`) }}</summary>
        <p class="pb-3 text-body text-muted">{{ t(`site.support.questions.${key}.text`) }}</p>
      </details>
    </UiCard>
    <UiCard id="delete-account" :title="t('site.support.delete.title')">
      <div class="flex flex-col gap-2 text-body text-ink">
        <p>{{ t('site.support.delete.text') }}</p>
        <p>{{ t('site.support.delete.after') }}</p>
        <p class="text-muted">{{ t('site.support.delete.cannot') }}</p>
      </div>
    </UiCard>
  </div>
</template>
