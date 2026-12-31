<script setup lang="ts">
// The one large number of a page (docs/06 section 6, "Hero"): smaller when it has so many digits that it would not fit
// on a phone.
const props = defineProps<{ amount: number; currency: string }>()

const { locale } = useI18n()
const size = computed(() => {
  const { sign, number } = moneyParts(props.amount, props.currency, locale.value)
  const length = sign.length + number.length
  if (length <= 7) return 'text-hero lg:text-hero-lg'
  return length <= 12 ? 'text-[2.375rem] leading-tight font-extrabold sm:text-hero lg:text-hero-lg' : 'text-page-title sm:text-[2.375rem]'
})
</script>

<template>
  <p class="max-w-full text-ink" :class="size" data-testid="account-figure">
    <!-- The currency of a figure this large is small (docs/design), so it says its own size. -->
    <UiMoney :amount="amount" :currency="currency" class="max-w-full flex-wrap [&>span:not(.ltr-run)]:text-[0.34em]" />
  </p>
</template>
