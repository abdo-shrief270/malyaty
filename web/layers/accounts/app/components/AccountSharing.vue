<script setup lang="ts">
import type { Account } from '../types/accounts'

// Who sees an account, for who may change that (`can.change_visibility`): hiding or sharing it, with one sentence that
// says what happens before it happens. The page asks again and does it.
const props = defineProps<{ account: Account }>()
const emit = defineEmits<{ ask: [action: 'hide' | 'share'] }>()

const { t } = useI18n()
const action = computed(() => (props.account.visibility === 'private' ? 'share' : 'hide'))
</script>

<template>
  <UiCard :title="t('accounts.details.visibility')" data-testid="account-sharing">
    <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2">
      <p :id="`account-${action}-text`" class="min-w-0 flex-1 basis-60 text-body text-ink">{{ t(`accounts.${action}.text`) }}</p>
      <UiButton :key="action" variant="secondary" size="sm" :aria-describedby="`account-${action}-text`" :data-testid="`account-${action}`" @click="emit('ask', action)">{{ t(`accounts.${action}.action`) }}</UiButton>
    </div>
  </UiCard>
</template>
