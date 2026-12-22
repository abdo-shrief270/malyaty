<script setup lang="ts">
// The parent of every page under /app, in the shell and in feature layers alike (a layer's
// `pages/app/<something>.vue` becomes a child of this route). It makes them all signed-in, workspace-scoped pages
// inside the product layout, so no page repeats that.
definePageMeta({ layout: 'app', middleware: ['auth', 'workspace'] })
</script>

<template>
  <NuxtPage />
</template>
