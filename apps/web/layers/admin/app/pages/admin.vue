<script setup lang="ts">
// The parent of every page of the super-admin panel. `auth` checks that somebody is signed in and brings them back
// here after sign-in; whether they may use the panel is the API's answer, which the layout waits for.
definePageMeta({ layout: 'admin', middleware: ['auth'] })
</script>

<template>
  <NuxtPage />
</template>
