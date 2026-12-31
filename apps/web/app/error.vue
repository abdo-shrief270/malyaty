<script setup lang="ts">
import type { NuxtError } from '#app'

// The page for what no screen handles: an address that does not exist, or the API out of reach while the app
// starts. One sentence and one way on, in the language of the address.
const props = defineProps<{ error: NuxtError }>()

const head = useLocaleHead()
const { t } = useI18n()
const localePath = useLocalePath()

const notFound = computed(() => props.error.statusCode === 404)

useHead(() => ({
  htmlAttrs: { lang: head.value.htmlAttrs?.lang, dir: head.value.htmlAttrs?.dir },
  title: t('app.name'),
  meta: [{ name: 'robots', content: 'noindex' }],
}))

function retry(): void {
  window.location.reload()
}
</script>

<template>
  <main class="mx-auto flex min-h-dvh max-w-md flex-col items-start justify-center gap-5 p-6">
    <ShellLogo size="lg" />
    <h1 class="text-page-title text-ink" data-testid="error-title">{{ notFound ? t('errors.not_found_title') : t('errors.unreachable_title') }}</h1>
    <p class="text-body text-muted">{{ notFound ? t('errors.not_found_text') : t('errors.unreachable_text') }}</p>
    <UiButton v-if="notFound" @click="clearError({ redirect: localePath('/') })">{{ t('errors.go_home') }}</UiButton>
    <UiButton v-else variant="secondary" @click="retry">{{ t('states.retry') }}</UiButton>
  </main>
</template>
