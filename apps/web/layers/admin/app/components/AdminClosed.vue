<script setup lang="ts">
import type { AdminAccessStatus } from '#layers/admin/app/composables/useAdminAccess'

// Why the panel does not open. For somebody who is not a super-admin it says no more than "not for this account":
// not what is here, nor who could open it. A super-admin gets the way on.
defineProps<{ status: Exclude<AdminAccessStatus, 'loading' | 'ready' | 'error'> }>()

defineEmits<{ retry: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()
</script>

<template>
  <div class="flex flex-col items-start gap-5" :data-testid="`admin-${status}`">
    <template v-if="status === 'forbidden'">
      <h1 class="text-page-title text-ink" data-testid="page-title">{{ t('admin.access.forbidden_title') }}</h1>
      <p class="text-body text-muted">{{ t('admin.access.forbidden_text') }}</p>
      <UiButton :to="localePath('/app')">{{ t('home.open_app') }}</UiButton>
    </template>
    <template v-else-if="status === 'two_factor_setup'">
      <h1 class="text-page-title text-ink" data-testid="page-title">{{ t('admin.access.two_factor_title') }}</h1>
      <p class="text-body text-muted">{{ t('admin.access.two_factor_text') }}</p>
      <div class="flex flex-wrap gap-3">
        <UiButton :to="localePath('/app/settings/security')" data-testid="to-security">{{ t('admin.access.two_factor_action') }}</UiButton>
        <UiButton variant="secondary" @click="$emit('retry')">{{ t('admin.access.check_again') }}</UiButton>
      </div>
    </template>
    <template v-else>
      <h1 class="text-page-title text-ink" data-testid="page-title">{{ t('admin.access.impersonating_title') }}</h1>
      <p class="text-body text-muted">{{ t('admin.access.impersonating_text') }}</p>
      <UiButton :to="localePath('/app')">{{ t('home.open_app') }}</UiButton>
    </template>
  </div>
</template>
