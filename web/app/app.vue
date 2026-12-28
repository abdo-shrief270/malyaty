<script setup lang="ts">
// Sets <html lang> and dir (rtl for Arabic) and the alternate-language links from the current locale.
const head = useLocaleHead()
const { t } = useI18n()

useHead(() => ({
  htmlAttrs: { lang: head.value.htmlAttrs?.lang, dir: head.value.htmlAttrs?.dir },
  link: head.value.link,
  meta: head.value.meta,
  titleTemplate: (title?: string) => (title ? `${title} · ${t('app.name')}` : t('app.name')),
}))
</script>

<template>
  <NuxtLayout>
    <NuxtPage />
  </NuxtLayout>
</template>
