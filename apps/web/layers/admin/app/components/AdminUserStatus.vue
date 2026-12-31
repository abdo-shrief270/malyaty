<script setup lang="ts">
import type { AdminUser } from '#layers/admin/app/types/admin'

// What is special about a user, in words: suspended, a super-admin, an address that is not confirmed.
defineProps<{ user: AdminUser }>()

const { t } = useI18n()
</script>

<template>
  <span class="inline-flex flex-wrap gap-x-3 gap-y-0.5" data-testid="user-status">
    <UiStatus v-if="user.suspended" kind="danger">{{ t('admin.users.status.suspended') }}</UiStatus>
    <UiStatus v-else kind="positive">{{ t('admin.users.status.active') }}</UiStatus>
    <UiStatus v-if="user.super_admin">{{ t('admin.users.status.super_admin') }}</UiStatus>
    <UiStatus v-if="!user.email_verified" kind="attention">{{ t('admin.users.status.unverified') }}</UiStatus>
  </span>
</template>
