<script setup lang="ts">
import type { Due } from '../types/contacts'

// How an amount stands, in a word: late, paid in part (and how much), paid, cancelled. Nothing for one that is simply
// open.
defineProps<{ due: Due }>()

const { t, locale } = useI18n()
</script>

<template>
  <span v-if="due.is_overdue || due.status !== 'open'" class="flex flex-wrap gap-x-3" data-testid="due-status">
    <UiStatus v-if="due.is_overdue" kind="attention">{{ t('dues.late') }}</UiStatus>
    <UiStatus v-if="due.status === 'partial'">{{ t('dues.paid_of', { paid: isolate(formatMoney(due.settled.amount, due.settled.currency, locale)), amount: isolate(formatMoney(due.amount.amount, due.amount.currency, locale)) }) }}</UiStatus>
    <UiStatus v-else-if="due.status === 'settled'" kind="positive">{{ t('dues.statuses.settled') }}</UiStatus>
    <UiStatus v-else-if="due.status === 'cancelled'">{{ t('dues.statuses.cancelled') }}</UiStatus>
  </span>
</template>
