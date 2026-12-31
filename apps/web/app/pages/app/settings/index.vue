<script setup lang="ts">
// /app/settings opens on the first section.
const localePath = useLocalePath()
await navigateTo(localePath('/app/settings/profile'), { replace: true })
</script>

<template>
  <UiSkeleton shape="form" />
</template>
