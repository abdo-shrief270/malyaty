<script setup lang="ts">
import type { ZakatPayment } from '../types/zakat'

// What was paid of one year, each leading to its transaction: cancelling that is how a payment is taken back.
defineProps<{ payments: ZakatPayment[] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const { money, paidText } = useZakatText()
const wordsOf = (payment: ZakatPayment): string => t('zakat.before.payment', { paid: paidText(payment), amount: money(payment.amount) })
</script>

<template>
  <ul class="flex flex-col">
    <li v-for="payment in payments" :key="payment.id" class="text-caption text-muted" :data-zakat-payment="payment.id">
      <NuxtLink v-if="payment.transaction_id && can('transactions.view')" :to="localePath(`/app/transactions/${payment.transaction_id}`)" class="touch-area hover:text-primary hover:underline">{{ payments.length > 1 ? wordsOf(payment) : paidText(payment) }}</NuxtLink>
      <template v-else>{{ payments.length > 1 ? wordsOf(payment) : paidText(payment) }}</template>
    </li>
  </ul>
</template>
