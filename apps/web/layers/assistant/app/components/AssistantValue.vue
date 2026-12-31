<script setup lang="ts">
import type { Money } from '~/types/api'
import type { CardRow } from '../types/assistant'

// A value on a card, shown by its kind.
const props = defineProps<{ type: CardRow['type']; value: string | Money }>()

const { locale } = useI18n()
const labels = useLabels()
const words = computed(() => {
  if (typeof props.value !== 'string') return ''
  if (props.type === 'date') return formatDate(props.value, locale.value)
  return props.type === 'feature' ? labels.moduleName(props.value) : props.value
})
</script>

<template>
  <UiMoney v-if="typeof value !== 'string'" :amount="value.amount" :currency="value.currency" />
  <bdi v-else>{{ words }}</bdi>
</template>
