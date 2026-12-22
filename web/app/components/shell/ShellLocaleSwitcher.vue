<script setup lang="ts">
// Switches between Arabic and English on the same page. For a signed-in user the choice is also saved to the
// profile (PATCH /me), so emails and the next sign-in follow it.
const { locale, locales } = useI18n()
const switchLocalePath = useSwitchLocalePath()
const session = useSession()
const api = useApi()
const impersonation = useImpersonation()

const others = computed(() => locales.value.filter((item) => item.code !== locale.value))

function remember(code: string): void {
  // Support staff changing the language while viewing an account must not change it for the user (the API would
  // refuse it anyway).
  if (session.user.value && !impersonation.state.value.active && (code === 'ar' || code === 'en')) {
    // Best effort: the page changes language either way.
    void api.patch('/me', { locale: code }).catch(() => undefined)
    session.user.value = { ...session.user.value, locale: code }
  }
}
</script>

<template>
  <NuxtLink
    v-for="item in others"
    :key="item.code"
    :to="switchLocalePath(item.code)"
    :lang="item.language"
    class="inline-flex min-h-11 items-center gap-3 rounded-nav px-3 text-body font-medium text-ink hover:bg-line"
    data-testid="switch-locale"
    @click="remember(item.code)"
  >
    <UiIcon name="globe" :size="22" class="text-muted" />
    {{ item.name }}
  </NuxtLink>
</template>
