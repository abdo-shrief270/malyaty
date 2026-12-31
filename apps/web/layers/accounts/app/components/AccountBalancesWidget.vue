<script setup lang="ts">
// The dashboard widget `account_balances`: what the accounts in use come to, as a stat tile that leads to the accounts.
defineProps<{ widgetKey?: string; size?: string }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const accounts = useAccounts()
const labels = useLabels()

onMounted(() => void accounts.freshen())

const totals = computed(() => accounts.totals.value)
const missing = computed(() => labels.list((totals.value?.missing_currencies ?? []).map((code) => currencyInText(code, locale.value))))
const isShort = computed(() => (totals.value?.net.amount ?? 0) < 0)
</script>

<template>
  <div v-if="accounts.pending.value" class="skeleton h-[84px] rounded-tile" role="status" data-testid="loading"><span class="sr-only">{{ t('states.loading') }}</span></div>
  <div v-else-if="accounts.error.value" class="rounded-tile bg-surface px-[18px] py-4"><UiErrorState :message="t('states.error')" @retry="accounts.refresh()" /></div>
  <NuxtLink v-else-if="totals" :to="localePath('/app/accounts')" class="block h-full min-h-[84px] rounded-tile bg-surface px-[18px] py-4 hover:bg-line" data-testid="account-balances">
    <template v-if="accounts.active.value.length">
      <span class="block text-caption text-muted">{{ t(isShort ? 'accounts.widget.short' : 'accounts.widget.have') }}</span>
      <span v-if="accounts.hasTotal.value" class="flex max-w-full flex-wrap items-baseline gap-x-1.5 text-stat text-ink lg:text-stat-lg">
        <span v-if="totals.is_converted" class="text-caption">{{ t('accounts.widget.about') }}</span>
        <UiMoney :amount="Math.abs(totals.net.amount)" :currency="totals.net.currency" class="max-w-full flex-wrap [&>.ltr-run]:break-all" />
      </span>
      <span v-if="missing" class="block text-caption text-attention">{{ t(accounts.hasTotal.value ? 'accounts.widget.partly' : 'accounts.widget.no_total', { currencies: missing }) }}</span>
    </template>
    <template v-else>
      <span class="block text-caption text-muted">{{ t('accounts.widget.none') }}</span>
      <span class="block text-body font-semibold text-primary">{{ t(accounts.canCreate.value ? 'accounts.add' : 'accounts.title') }}</span>
    </template>
  </NuxtLink>
</template>
