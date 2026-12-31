<script setup lang="ts">
// Sets <html lang> and dir (rtl for Arabic) and the alternate-language links from the current locale.
const head = useLocaleHead()
const { t, locale } = useI18n()

useHead(() => ({
  htmlAttrs: { lang: head.value.htmlAttrs?.lang, dir: head.value.htmlAttrs?.dir },
  // The manifest and the two names are what a phone shows when the app is installed (server/utils/pwa.ts).
  link: [...(head.value.link ?? []), { rel: 'manifest', href: locale.value === 'en' ? '/en/manifest.webmanifest' : '/manifest.webmanifest' }],
  meta: [...(head.value.meta ?? []), { name: 'theme-color', content: '#ffffff' }, { name: 'apple-mobile-web-app-title', content: t('app.name') }],
  titleTemplate: (title?: string) => (title ? `${title} · ${t('app.name')}` : t('app.name')),
}))
</script>

<template>
  <NuxtLayout>
    <NuxtPage />
  </NuxtLayout>
</template>
