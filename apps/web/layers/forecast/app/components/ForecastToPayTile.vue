<script setup lang="ts">
// A stat tile that goes with the number at the top: what is to be paid until then.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const safe = useSafeToSpend()
const { day, isPayday } = useForecastText()

const label = computed(() => {
  const until = safe.data.value?.until
  if (!until) return ''
  return until.reason === 'income' && isPayday(until.title) ? t('forecast.to_pay.payday') : t('forecast.to_pay.until', { day: day(until.on) })
})
</script>

<template>
  <p v-if="!safe.canSee.value" class="h-full min-h-[84px] rounded-tile bg-surface px-[18px] py-4 text-caption text-muted" data-testid="to-pay-closed">{{ t('forecast.no_access') }}</p>
  <div v-else-if="safe.pending.value" class="skeleton h-[84px] rounded-tile" aria-hidden="true" />
  <NuxtLink v-else :to="localePath({ path: '/app/ahead', hash: '#worked-out' })" class="block h-full min-h-[84px] rounded-tile bg-surface px-[18px] py-4 hover:bg-line" data-testid="to-pay">
    <template v-if="safe.data.value">
      <span class="block text-caption text-muted">{{ label }}</span>
      <UiMoney v-bind="safe.data.value.goes_out" class="max-w-full flex-wrap text-stat text-ink lg:text-stat-lg [&>.ltr-run]:break-all" />
    </template>
    <!-- The number at the top says what went wrong, with a way to try again. -->
    <span v-else class="text-caption text-muted">{{ t('forecast.to_pay.unknown') }}</span>
  </NuxtLink>
</template>
