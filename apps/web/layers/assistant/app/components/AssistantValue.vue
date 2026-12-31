<script setup lang="ts">
import type { Money } from '~/types/api'
import type { CardRow } from '../types/assistant'

// A value on a card, shown by its kind. One of a kind this app does not know yet is shown as it is.
const props = defineProps<{ type: CardRow['type']; value: string | Money }>()

const { locale } = useI18n()
const labels = useLabels()
const amount = computed(() => (typeof props.value === 'object' && Number.isSafeInteger(props.value.amount) ? props.value : null))
const words = computed(() => {
  if (typeof props.value !== 'string') return amount.value ? '' : String(props.value)
  if (props.type === 'date') return formatDate(props.value, locale.value)
  return props.type === 'feature' ? labels.moduleName(props.value) : props.value
})
</script>

<template>
  <UiMoney v-if="amount" :amount="amount.amount" :currency="amount.currency" />
  <bdi v-else>{{ words }}</bdi>
</template>
