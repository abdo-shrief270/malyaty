<script setup lang="ts">
import type { Unsure } from '../composables/useOncePost'

// It may be recorded: what is known, and the way to find out. Sending the same again does no harm (useOncePost()); only
// when the API keeps its first answer is a new one needed, and that one is asked for on purpose.
defineProps<{ unsure: Unsure; pending?: boolean }>()
defineEmits<{ again: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()
</script>

<template>
  <UiNotice kind="attention" data-testid="unsure" :data-unsure="unsure">
    {{ t(`transactions.unsure.${unsure}`) }}
    <template #action>
      <!-- Beside this one, where everything typed stays. -->
      <a :href="localePath('/app/transactions')" target="_blank" class="inline-flex min-h-11 items-center rounded-nav px-1 text-button text-primary underline-offset-4 hover:underline" data-testid="look-in-list">{{ t('transactions.unsure.look') }}</a>
      <UiButton v-if="unsure === 'stuck'" variant="secondary" size="sm" :disabled="pending" data-testid="save-as-new" @click="$emit('again')">{{ t('transactions.unsure.again') }}</UiButton>
    </template>
  </UiNotice>
</template>
