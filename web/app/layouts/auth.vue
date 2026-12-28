<script setup lang="ts">
// The frame of the screens a guest sees: sign in, register, password reset, email confirmation, an invitation.
// The logo, the language switch and one narrow column on the white ground.
const localePath = useLocalePath()

useHead({ meta: [{ name: 'robots', content: 'noindex, nofollow' }] })
</script>

<template>
  <div class="flex min-h-dvh flex-col">
    <ShellImpersonationBanner />
    <header class="flex items-center justify-between gap-4 px-5 py-4 lg:px-8">
      <ShellLogo :to="localePath('/')" />
      <ShellLocaleSwitcher />
    </header>
    <main id="main" class="flex flex-1 justify-center px-5 pt-6 pb-12 lg:pt-12">
      <div class="w-full max-w-md">
        <slot />
      </div>
    </main>
    <UiToasts />
  </div>
</template>
