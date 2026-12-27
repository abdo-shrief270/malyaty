<script setup lang="ts">
import type { Due } from '../types/contacts'

// How an amount stands, in a word: late, paid in part (and how much), paid, cancelled, and what waits to count.
// Nothing for one that is simply open.
//
//   parts   how much is paid and waits; the page of one has <DueProgress> for that
withDefaults(defineProps<{ due: Due; parts?: boolean }>(), { parts: true })

const { t, locale } = useI18n()
</script>

<template>
  <span v-if="due.is_overdue || ['settled', 'cancelled'].includes(due.status) || (parts && (due.status === 'partial' || due.waiting.amount))" class="flex flex-wrap gap-x-3" data-testid="due-status">
    <UiStatus v-if="due.is_overdue" kind="attention">{{ t('dues.late') }}</UiStatus>
    <UiStatus v-if="parts && due.status === 'partial'">{{ t('dues.paid_of', { paid: isolate(formatMoney(due.settled.amount, due.settled.currency, locale)), amount: isolate(formatMoney(due.amount.amount, due.amount.currency, locale)) }) }}</UiStatus>
    <UiStatus v-else-if="due.status === 'settled'" kind="positive">{{ t('dues.statuses.settled') }}</UiStatus>
    <UiStatus v-else-if="due.status === 'cancelled'">{{ t('dues.statuses.cancelled') }}</UiStatus>
    <UiStatus v-if="parts && due.waiting.amount" kind="attention" data-testid="due-waiting">{{ t('dues.waiting_of', { amount: isolate(formatMoney(due.waiting.amount, due.waiting.currency, locale)) }) }}</UiStatus>
  </span>
</template>
