<script setup lang="ts">
// The frame of the public pages (WP-608): the logo, the way in, and the other pages at the bottom. Pre-rendered, so
// nothing here asks who is signed in: "Sign in" opens /app, which lets a signed-in person straight through.
const { t, locale, locales } = useI18n()
const localePath = useLocalePath()
const switchLocalePath = useSwitchLocalePath()
const others = computed(() => locales.value.filter((item) => item.code !== locale.value))
const pages = ['privacy', 'terms', 'support'] as const
</script>

<template>
  <div class="flex min-h-dvh flex-col">
    <header class="mx-auto flex w-full max-w-6xl items-center justify-between gap-3 px-5 py-4 lg:px-8">
      <ShellLogo :to="localePath('/')" />
      <nav :aria-label="t('site.nav.label')" class="flex items-center gap-1 lg:gap-3">
        <NuxtLink v-for="item in others" :key="item.code" :to="switchLocalePath(item.code)" :lang="item.language" class="inline-flex min-h-11 items-center rounded-nav px-3 text-body font-medium text-ink hover:bg-surface" data-testid="switch-locale">{{ item.name }}</NuxtLink>
        <UiButton :to="localePath('/app')" variant="secondary" size="sm" data-testid="open-app">{{ t('site.nav.sign_in') }}</UiButton>
      </nav>
    </header>
    <main id="main" class="flex-1">
      <slot />
    </main>
    <footer class="border-t border-line">
      <nav :aria-label="t('site.nav.footer')" class="mx-auto flex w-full max-w-6xl flex-wrap gap-x-3 px-2 py-4 lg:px-5">
        <NuxtLink v-for="page in pages" :key="page" :to="localePath(`/${page}`)" class="inline-flex min-h-11 items-center rounded-nav px-3 text-body font-medium text-muted hover:text-ink" :data-testid="`footer-${page}`">{{ t(`site.nav.${page}`) }}</NuxtLink>
      </nav>
    </footer>
  </div>
</template>
