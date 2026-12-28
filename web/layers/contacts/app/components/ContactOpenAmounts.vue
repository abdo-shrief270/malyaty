<script setup lang="ts">
import type { ContactOpenBalance } from '../types/contacts'

// What is open with a contact, in words and in each currency: "Owes you EGP 4,250 · USD 100". Amounts of different
// currencies stand side by side; adding them up is the API's business.
const props = defineProps<{ balance: ContactOpenBalance }>()

const { t } = useI18n()
const lines = computed(() => (['receivable', 'payable'] as const).filter((direction) => props.balance[direction].length))
</script>

<template>
  <div v-if="lines.length" class="flex flex-col gap-0.5 sm:items-end" data-testid="open-amounts">
    <p v-for="direction in lines" :key="direction" class="flex flex-wrap items-baseline gap-x-2" :data-direction="direction">
      <span class="text-caption text-muted">{{ t(`dues.directions.${direction}.of_them`) }}</span>
      <UiMoney v-for="money in balance[direction]" :key="money.currency" v-bind="money" class="wrap-anywhere text-amount text-ink" />
    </p>
  </div>
</template>
