<script setup lang="ts">
// The rows of a list card, separated by a 1px `line`. Put <UiListRow> inside, and the list inside a <UiCard>.
</script>

<template>
  <ul class="divide-y divide-line">
    <slot />
  </ul>
</template>
