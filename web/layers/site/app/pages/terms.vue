<script setup lang="ts">
definePageMeta({ layout: 'site' })

const sections = [
  { key: 'service', text: true },
  { key: 'account', items: ['age', 'true', 'safe'] },
  { key: 'data', text: true },
  { key: 'workspace', text: true },
  { key: 'use', items: ['law', 'harm', 'files'], after: true },
  { key: 'price', text: true },
  { key: 'limits', text: true },
  { key: 'end', text: true },
  { key: 'law', text: true },
  { key: 'changes', text: true },
  { key: 'contact', contact: true },
]
</script>

<template>
  <SiteLegalPage page="terms" :updated-on="LEGAL_VERSION" :sections="sections" />
</template>
