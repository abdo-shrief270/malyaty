<script setup lang="ts">
import type { Holding, MetalPrice } from '../types/holdings'

// What a gram of this gold costs, where the price comes from, and one's own instead. The price stands in the worth of the holding; whether
// it is the world price is in the list of prices.
const props = defineProps<{ holding: Holding }>()
const emit = defineEmits<{ saved: [] }>()

const { t } = useI18n()
const { can } = useCapabilities()
const { money, reckoned } = useHoldingText()
const prices = useMetalPrices()
const open = ref(false)

const gram = computed(() => prices.of('gold', props.holding.karat ?? 21))
const story = computed(() => {
  const { price_per_gram: price, on } = props.holding.worth
  return price && props.holding.grams ? reckoned(props.holding.grams, props.holding.karat ?? 21, price, on) : t('worth.price.unknown_gold')
})
const estimatePaid = computed(() => {
  const { worth: { amount }, purchase_amount: paid } = props.holding
  if (!amount || !paid || paid.currency !== amount.currency || paid.amount === amount.amount) return null
  const more = amount.amount - paid.amount
  return t(more > 0 ? 'worth.price.more_than_paid' : 'worth.price.less_than_paid', { amount: money({ amount: Math.abs(more), currency: paid.currency }) })
})
function onSaved(price: MetalPrice): void {
  prices.put(price)
  emit('saved')
}
watch(open, (isOpen) => {
  if (!isOpen) void keepFocusOn('[data-testid="type-price"]')
})
</script>

<template>
  <UiCard :title="t('worth.price.title')" data-testid="gold-price">
    <p class="text-body text-ink">{{ story }}</p>
    <p v-if="estimatePaid" class="text-body text-ink" data-testid="since-bought">{{ estimatePaid }}</p>
    <p v-if="gram" class="mt-2 text-caption text-muted" data-testid="world-price">{{ t(gram.source === 'own' ? 'worth.price.is_own' : 'worth.price.is_world') }}</p>
    <UiButton v-if="can('holdings.manage')" variant="link" class="mt-1" data-testid="type-price" @click="open = true">{{ t('worth.price.type') }}</UiButton>
    <MetalPriceDialog v-model:open="open" :karat="holding.karat ?? 21" @saved="onSaved" />
  </UiCard>
</template>
