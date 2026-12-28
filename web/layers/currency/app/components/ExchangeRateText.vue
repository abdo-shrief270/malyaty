<script setup lang="ts">
// "1 USD = 54.23 EGP", in Arabic "1 US$ = 54.23 ج.م": one side of rateSides(rate).
//
//   <ExchangeRateText v-bind="rateSides(rate)[0]" />
//
// The number comes ready for show (formatDecimal()); `≈` says that it was turned round from a rounded rate.
defineProps<{ unit: string; currency: string; number: string; approximate?: boolean }>()

const { locale } = useI18n()
</script>

<template>
  <!-- Each piece runs its own way, so the sentence reads in the direction of the page. -->
  <span class="tabular-nums" data-testid="exchange-rate"><span class="whitespace-nowrap"><bdi>1</bdi> <bdi>{{ currencyLabel(unit, locale) }}</bdi></span> {{ approximate ? '≈' : '=' }} <span class="whitespace-nowrap"><bdi class="ltr-run">{{ number }}</bdi> <bdi>{{ currencyLabel(currency, locale) }}</bdi></span></span>
</template>
