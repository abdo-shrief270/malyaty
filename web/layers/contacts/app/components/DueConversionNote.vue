<script setup lang="ts">
import type { Conversion } from '../types/contacts'

// What a total in the base currency holds: that other currencies are in it at today's rates, and which are missing.
const props = defineProps<{ conversion: Conversion }>()

const { t, locale } = useI18n()
const labels = useLabels()
const missing = computed(() => labels.list(props.conversion.unconverted_currencies.map((code) => currencyInText(code, locale.value))))
</script>

<template>
  <div v-if="conversion.is_converted || conversion.unconverted_currencies.length" class="flex flex-col gap-1 text-caption">
    <p v-if="conversion.is_converted" class="text-muted" data-testid="converted">{{ t('dues.totals.converted') }}</p>
    <p v-if="conversion.unconverted_currencies.length" class="font-semibold text-attention" data-testid="unconverted">{{ t('dues.totals.unconverted', { currencies: missing }) }}</p>
  </div>
</template>
