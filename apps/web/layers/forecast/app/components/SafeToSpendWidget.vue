<script setup lang="ts">
// The widget `safe_to_spend`: the number the home page opens with. Below zero it has words of its own, not only a minus.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const accounts = useAccounts()
const safe = useSafeToSpend()
const { untilText, missingText } = useForecastText()

const isShort = computed(() => (safe.data.value?.amount.amount ?? 0) < 0)
/** With nothing to count, a zero would say that there is no money. */
const hasNoAccount = computed(() => !!accounts.list.value && !accounts.active.value.length)

async function retry(): Promise<void> {
  await safe.retry()
  await keepFocus('[data-testid="safe-to-spend"]')
}
</script>

<template>
  <section class="outline-none" tabindex="-1" :aria-label="t('forecast.safe.title')" data-testid="safe-to-spend">
    <template v-if="!safe.canSee.value">
      <p class="text-section font-medium! text-muted">{{ t('forecast.safe.title') }}</p>
      <p class="mt-1 text-body text-muted" data-testid="safe-closed">{{ t('forecast.no_access') }}</p>
    </template>
    <div v-else-if="safe.pending.value" role="status" data-testid="loading">
      <span class="sr-only">{{ t('states.loading') }}</span>
      <div aria-hidden="true" class="skeleton h-[136px] max-w-md rounded-card" />
    </div>
    <UiErrorState v-else-if="safe.error.value || !safe.data.value" :error="safe.error.value" @retry="retry" />
    <template v-else-if="hasNoAccount">
      <p class="text-section font-medium! text-muted">{{ t('forecast.safe.title') }}</p>
      <p class="mt-1 max-w-prose text-body text-ink">{{ t('forecast.safe.no_account') }}</p>
      <UiButton v-if="accounts.canCreate.value" class="mt-3" variant="secondary" icon="plus" :to="localePath('/app/accounts')" data-testid="safe-add-account">{{ t('accounts.add') }}</UiButton>
    </template>
    <template v-else>
      <p class="text-section font-medium! text-muted" data-testid="safe-label">{{ t(isShort ? 'forecast.safe.short' : 'forecast.safe.title') }}</p>
      <UiMoney :amount="Math.abs(safe.data.value.amount.amount)" :currency="safe.data.value.amount.currency" class="max-w-full flex-wrap text-hero text-ink lg:text-hero-lg [&>:not(.ltr-run)]:text-[1.625rem] [&>.ltr-run]:break-all" data-testid="safe-amount" />
      <p class="flex flex-wrap items-center gap-x-3 text-body text-muted">
        <span data-testid="safe-until">{{ untilText(safe.data.value) }}</span>
        <NuxtLink :to="localePath({ path: '/app/ahead', hash: '#worked-out' })" class="inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="safe-how">{{ t('forecast.safe.how') }}</NuxtLink>
      </p>
      <ForecastWaitingIncome :movements="safe.data.value.waiting_income" />
      <p v-if="safe.data.value.missing_currencies.length" class="text-caption text-attention" data-testid="safe-missing">{{ missingText(safe.data.value.missing_currencies) }}</p>
    </template>
  </section>
</template>
