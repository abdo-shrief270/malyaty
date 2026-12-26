<script setup lang="ts">
import { ArrowLeft } from '@lucide/vue'

// From an account back to the list of all of them.
const { t } = useI18n()
const localePath = useLocalePath()
</script>

<template>
  <NuxtLink :to="localePath('/app/accounts')" class="mb-2 inline-flex min-h-11 items-center gap-2 rounded-nav text-body font-semibold text-primary hover:text-primary-strong" data-testid="back">
    <UiIcon :icon="ArrowLeft" :size="20" directional />
    {{ t('accounts.all') }}
  </NuxtLink>
</template>
