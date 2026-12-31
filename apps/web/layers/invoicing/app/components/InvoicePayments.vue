<script setup lang="ts">
import type { InvoiceWithItems } from '../types/invoicing'

// What the client paid. A payment is taken off, or tied to a transaction that is there already, where the amount owed is.
defineProps<{ invoice: InvoiceWithItems }>()
defineEmits<{ pay: [] }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const { day } = useWorkText()
</script>

<template>
  <UiCard :title="t('invoices.one.payments.title')" data-testid="invoice-payments">
    <UiList v-if="invoice.payments.length">
      <UiListRow v-for="payment in invoice.payments" :key="payment.id" :data-payment-id="payment.id">
        <template #title>
          <NuxtLink v-if="payment.transaction_id && can('transactions.view')" :to="localePath(`/app/transactions/${payment.transaction_id}`)" class="touch-area hover:text-primary">{{ day(payment.occurred_on) }}</NuxtLink>
          <template v-else>{{ formatDate(payment.occurred_on, locale) }}</template>
        </template>
        <template v-if="payment.status !== 'posted'" #caption>{{ t(payment.status === 'void' ? 'invoices.one.payments.void' : 'invoices.one.payments.waiting') }}</template>
        <template #end><UiMoney v-bind="payment.amount" :plus="payment.status === 'posted'" class="text-amount" :class="{ 'text-muted line-through': payment.status === 'void' }" /></template>
      </UiListRow>
    </UiList>
    <p v-else class="text-body text-muted">{{ t(invoice.status === 'draft' ? 'invoices.one.payments.draft' : invoice.can.pay ? 'invoices.one.payments.empty' : 'invoices.one.payments.empty_viewer') }}</p>
    <div v-if="invoice.can.pay || (invoice.payments.length && invoice.due_id && can('dues.view'))" class="mt-3 flex flex-wrap items-center gap-3">
      <UiButton v-if="invoice.can.pay" variant="soft" size="sm" icon="plus" data-testid="pay-again" @click="$emit('pay')">{{ t('invoices.one.pay') }}</UiButton>
      <NuxtLink v-if="invoice.payments.length && invoice.due_id && can('dues.view')" :to="localePath(`/app/dues/${invoice.due_id}`)" class="inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="change-payments">{{ t('invoices.one.payments.change') }}</NuxtLink>
    </div>
  </UiCard>
</template>
