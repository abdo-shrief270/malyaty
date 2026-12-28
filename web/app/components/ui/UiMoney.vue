<script setup lang="ts">
// An amount of money: integer minor units plus the currency (CLAUDE.md rule 3). Western digits, the currency
// smaller and `muted`, after the number in Arabic and before it in English, and the digits laid out left to
// right also inside Arabic text (docs/06 section 5). `plus` marks incoming money with a `+` and `positive`.
const props = withDefaults(defineProps<{ amount: number; currency: string; plus?: boolean; decimals?: 'auto' | 'always' }>(), {
  plus: false,
  decimals: 'auto',
})

const { locale } = useI18n()
const parts = computed(() => moneyParts(props.amount, props.currency, locale.value, { plus: props.plus, decimals: props.decimals }))
</script>

<template>
  <!-- In reading order: the number then the currency in Arabic, the code then the number in English. The digits
       themselves always run left to right. -->
  <span class="inline-flex items-baseline gap-1.5 tabular-nums" :class="plus && amount > 0 ? 'text-positive' : ''" data-testid="money">
    <span v-if="parts.currencyFirst" class="text-[0.72em] font-normal text-muted">{{ parts.currency }}</span>
    <span class="ltr-run">{{ parts.sign }}{{ parts.number }}</span>
    <!-- A label of its own direction: "US$" inside Arabic text would read "$US". -->
    <bdi v-if="!parts.currencyFirst" class="text-[0.72em] font-normal text-muted">{{ parts.currency }}</bdi>
  </span>
</template>
