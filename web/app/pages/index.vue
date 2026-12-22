<script setup lang="ts">
// Placeholder for the marketing pages (WP-608). Pre-rendered in Arabic (/) and English (/en).
const { t, locale, locales } = useI18n()
const switchLocalePath = useSwitchLocalePath()
const localePath = useLocalePath()
const others = computed(() => locales.value.filter((l) => l.code !== locale.value))
</script>

<template>
  <main class="mx-auto flex min-h-dvh max-w-xl flex-col items-start justify-center gap-4 p-6">
    <h1 class="text-3xl font-bold" data-testid="app-name">{{ t('app.name') }}</h1>
    <p class="text-lg">{{ t('app.tagline') }}</p>
    <nav class="flex gap-4">
      <NuxtLink :to="localePath('/app')" class="underline" data-testid="open-app">{{ t('home.open_app') }}</NuxtLink>
      <NuxtLink v-for="l in others" :key="l.code" :to="switchLocalePath(l.code)" class="underline" data-testid="switch-locale">
        {{ l.name }}
      </NuxtLink>
    </nav>
  </main>
</template>
