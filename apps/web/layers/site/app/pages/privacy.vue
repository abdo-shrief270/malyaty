<script setup lang="ts">
// The privacy policy. It says what the code does: when something is collected, kept or shared in another way, change
// the words in both languages and the day below.
definePageMeta({ layout: 'site' })

const sections = [
  { key: 'collect', items: ['account', 'money', 'people', 'files', 'chats', 'messages', 'technical', 'use', 'cost', 'note'], after: true },
  { key: 'why', items: ['service', 'security', 'improve', 'email'], after: true },
  { key: 'see', items: ['members', 'ideas', 'support', 'providers', 'claude', 'push', 'authorities'], after: true },
  { key: 'protect', items: ['transport', 'separate', 'backups', 'two_step'], after: true },
  { key: 'keep', items: ['open', 'chats', 'messages', 'use', 'closed', 'backups', 'shared'] },
  { key: 'rights', items: ['see', 'take', 'delete', 'claude', 'withdraw', 'complain'] },
  { key: 'cookies', text: true },
  { key: 'age', text: true },
  { key: 'changes', text: true },
  { key: 'contact', contact: true },
]
</script>

<template>
  <SiteLegalPage page="privacy" :updated-on="LEGAL_VERSION" :sections="sections" />
</template>
