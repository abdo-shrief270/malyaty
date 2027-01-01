<script setup lang="ts">
import type { WorthPart } from '../types/holdings'

// What a total leaves out, and what to do about it: a price of gold that is not known, a currency without a rate, and what the role of
// somebody does not show them. Also for the page of zakat.
//
//   typePrice    somebody wants to type the price: open the dialog for it, and load the total again after
withDefaults(defineProps<{ withoutPrice?: { id: string; name: string }[]; currencies?: string[]; leavesOut?: WorthPart[] }>(), { withoutPrice: () => [], currencies: () => [], leavesOut: () => [] })
defineEmits<{ typePrice: [] }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const labels = useLabels()
const canPrice = computed(() => can('holdings.manage'))
const canRate = computed(() => can('multi_currency.manage'))
const names = (codes: string[]): string => labels.list(codes.map((code) => currencyInText(code, locale.value)))
</script>

<template>
  <div v-if="withoutPrice.length || currencies.length || leavesOut.length" class="flex flex-col gap-3" data-testid="worth-gaps">
    <UiNotice v-if="withoutPrice.length" kind="attention" data-testid="gap-price">
      {{ t('worth.missing.price', { names: labels.list(withoutPrice.map((item) => isolate(item.name))) }) }}
      <template v-if="!canPrice">{{ t('worth.missing.price_ask') }}</template>
      <template v-if="canPrice" #action><UiButton variant="secondary" size="sm" class="bg-ground!" data-testid="gap-type-price" @click="$emit('typePrice')">{{ t('worth.price.type_gold') }}</UiButton></template>
    </UiNotice>
    <UiNotice v-if="currencies.length" kind="attention" data-testid="gap-currency">
      {{ t('worth.missing.currency', { currencies: names(currencies) }) }}
      <template v-if="!canRate">{{ t('worth.missing.currency_ask') }}</template>
      <template v-if="canRate" #action><UiButton variant="secondary" size="sm" class="bg-ground!" :to="localePath('/app/settings/exchange-rates')" data-testid="gap-type-rate">{{ t('worth.missing.type_rate') }}</UiButton></template>
    </UiNotice>
    <p v-for="part in leavesOut" :key="part" class="flex items-start gap-3 px-1 text-caption text-muted" :data-left-out="part"><UiIcon name="info" :size="20" class="shrink-0" />{{ t(`worth.missing.${part}`) }}</p>
  </div>
</template>
