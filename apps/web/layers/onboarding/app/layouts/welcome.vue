<script setup lang="ts">
// The frame of the first questions: white, one narrow column, nothing to wander off to.
const workspaces = useWorkspaces()

useHead({ meta: [{ name: 'robots', content: 'noindex, nofollow' }] })
</script>

<template>
  <div class="flex min-h-dvh flex-col">
    <ShellImpersonationBanner />
    <main id="main" class="mx-auto flex w-full max-w-[760px] flex-1 flex-col px-5 pt-4 pb-6 lg:pt-6 lg:pb-16">
      <UiErrorState v-if="!workspaces.loaded.value" :error="workspaces.error.value" class="m-auto" @retry="workspaces.load(true)" />
      <slot v-else />
    </main>
    <UiToasts />
  </div>
</template>
