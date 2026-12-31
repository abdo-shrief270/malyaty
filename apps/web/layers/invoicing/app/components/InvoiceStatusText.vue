<script setup lang="ts">
import type { Invoice } from '../types/invoicing'

const props = defineProps<{ invoice: Invoice }>()
const { statusOf } = useInvoiceText()
const status = computed(() => statusOf(props.invoice))
</script>

<template>
  <UiStatus :kind="status.kind === 'primary' ? 'neutral' : status.kind" :class="{ 'text-primary!': status.kind === 'primary' }" :data-status="invoice.status">{{ status.text }}</UiStatus>
</template>
