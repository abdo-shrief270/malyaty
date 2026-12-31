<script setup lang="ts">
import type { Unsure } from '../composables/useOncePost'

// It may be recorded: what is known, and the way to find out. Sending the same again does no harm (useOncePost()); only
// when the API keeps its first answer is a new one needed, and that one is asked for on purpose.
//
//   to, words   where the form of another layer sends people to look, and its sentences (lost, running, stuck, look, again)
withDefaults(defineProps<{ unsure: Unsure; pending?: boolean; to?: string; words?: string }>(), { pending: false, to: '/app/transactions', words: 'transactions.unsure' })
defineEmits<{ again: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()
</script>

<template>
  <UiNotice kind="attention" data-testid="unsure" :data-unsure="unsure">
    {{ t(`${words}.${unsure}`) }}
    <template #action>
      <!-- Beside this one, where everything typed stays. -->
      <a :href="localePath(to)" target="_blank" class="inline-flex min-h-11 items-center rounded-nav px-1 text-button text-primary underline-offset-4 hover:underline" data-testid="look-in-list">{{ t(`${words}.look`) }}</a>
      <UiButton v-if="unsure === 'stuck'" variant="secondary" size="sm" :disabled="pending" data-testid="save-as-new" @click="$emit('again')">{{ t(`${words}.again`) }}</UiButton>
    </template>
  </UiNotice>
</template>
