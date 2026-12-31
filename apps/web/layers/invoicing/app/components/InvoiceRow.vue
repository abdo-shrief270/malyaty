<script setup lang="ts">
import type { Invoice } from '../types/invoicing'

// One invoice in a list: who, which and when, how much and how far. All of it leads to the invoice.
defineProps<{ invoice: Invoice }>()

const localePath = useLocalePath()
const { captionOf } = useInvoiceText()
</script>

<template>
  <UiListRow class="relative" :caption="captionOf(invoice)" :data-invoice-id="invoice.id">
    <template #title>
      <NuxtLink :to="localePath(`/app/invoices/${invoice.id}`)" class="after:absolute after:inset-0 after:rounded-nav focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ invoice.contact.name }}</bdi></NuxtLink>
    </template>
    <template #end>
      <div class="flex flex-col items-end">
        <UiMoney v-bind="invoice.total" class="text-amount text-ink" :class="{ 'text-muted! line-through': invoice.status === 'void' }" />
        <InvoiceStatusText :invoice="invoice" />
      </div>
    </template>
  </UiListRow>
</template>
