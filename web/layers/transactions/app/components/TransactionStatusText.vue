<script setup lang="ts">
import type { Transaction } from '../types/transactions'

// Where a transaction stands, in a word. A recorded one is the normal case and needs none.
const props = defineProps<{ transaction: Pick<Transaction, 'status' | 'occurred_on'> }>()

const { t } = useI18n()
const { today } = useExchangeRates()
const status = computed(() => shownStatus(props.transaction, today.value))
</script>

<template>
  <UiStatus v-if="status !== 'posted'" :kind="status === 'pending' ? 'attention' : 'neutral'" :data-status="status">{{ t(`transactions.statuses.${status}`) }}</UiStatus>
</template>
