<script setup lang="ts">
// Placeholder for the product shell (WP-005). Everything under /app renders in the browser only.
const { t } = useI18n()
useHead({ meta: [{ name: 'robots', content: 'noindex, nofollow' }] })
</script>

<template>
  <main class="mx-auto flex min-h-dvh max-w-xl flex-col items-start justify-center gap-4 p-6">
    <h1 class="text-2xl font-bold" data-testid="shell-title">{{ t('app.name') }}</h1>
    <p>{{ t('shell.placeholder') }}</p>
  </main>
</template>
