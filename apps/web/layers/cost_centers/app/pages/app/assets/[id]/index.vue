<script setup lang="ts">
const id = String(useRoute().params.id)
</script>

<template>
  <AssetView :id="id" />
</template>
