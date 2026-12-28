<script setup lang="ts">
import type { AdminUserRef } from '#layers/admin/app/types/admin'

// A user in a list or a fact: the name, which opens their page, over the email address.
defineProps<{ user: AdminUserRef }>()

const localePath = useLocalePath()
</script>

<template>
  <span class="inline-flex min-w-0 max-w-full flex-col">
    <NuxtLink :to="localePath(`/admin/users/${user.id}`)" class="font-semibold break-words text-primary hover:text-primary-strong hover:underline"><bdi>{{ user.name }}</bdi></NuxtLink>
    <span class="text-caption break-all text-muted"><span class="ltr-run">{{ user.email }}</span></span>
  </span>
</template>
